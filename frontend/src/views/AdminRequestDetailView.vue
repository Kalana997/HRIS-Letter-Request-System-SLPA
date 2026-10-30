<script setup>
import { computed, ref, nextTick, watch, onBeforeUnmount } from 'vue'
import { useRoute } from 'vue-router'
import {
  fetchAdminLetterRequest,
  generateAdminLetterPreview,
  downloadAdminLetterPreview,
  approveAdminLetterRequest,
  rejectAdminLetterRequest,
} from '@/services/letterRequests'
import AdminLayout from '@/components/admin/AdminLayout.vue'
import AdminIcon from '@/components/admin/AdminIcon.vue'
import ApprovedLetterDocuments from '@/components/ApprovedLetterDocuments.vue'
import {
  formatDisplayName,
  formatLocalDateTime,
  formatDateOnly,
} from '@/services/displayFormatting'

const route = useRoute(),
  request = ref(null),
  loading = ref(true),
  loadError = ref('')
const generating = ref(false),
  documents = ref([]),
  previewError = ref(''),
  previewErrorStatus = ref(0)
const missingFields = ref([]),
  missingPlaceholders = ref([]),
  unresolved = ref([]),
  previewValidation = ref([])
const downloading = ref(''),
  fileError = ref('')
const reviewing = ref(false),
  reviewError = ref(''),
  reviewIssues = ref([]),
  reviewMissing = ref([])
let sequence = 0
const blobUrls = new Set(),
  revokeTimers = new Set()
function releaseBlobs() {
  revokeTimers.forEach((timer) => clearTimeout(timer))
  revokeTimers.clear()
  blobUrls.forEach((url) => URL.revokeObjectURL(url))
  blobUrls.clear()
}
function clearPreview() {
  documents.value = []
  previewError.value = ''
  previewErrorStatus.value = 0
  missingFields.value = []
  missingPlaceholders.value = []
  unresolved.value = []
  previewValidation.value = []
  fileError.value = ''
  releaseBlobs()
}
async function loadRequest() {
  const current = ++sequence,
    id = String(route.params.id || '')
  request.value = null
  loading.value = true
  loadError.value = ''
  reviewError.value = ''
  reviewIssues.value = []
  reviewMissing.value = []
  generating.value = false
  downloading.value = ''
  clearPreview()
  dialog.value?.close()
  try {
    const result = await fetchAdminLetterRequest(id)
    if (current === sequence) request.value = result
  } catch (failure) {
    if (current === sequence)
      loadError.value =
        failure instanceof Error ? failure.message : 'Unable to load the letter request.'
  } finally {
    if (current === sequence) loading.value = false
  }
}
const employeeFields = [
  ['emp_no', 'Employee No.'],
  ['service_no', 'Service No.'],
  ['full_name', 'Full Name'],
  ['designation', 'Designation'],
  ['employee_category', 'Employee Category'],
  ['salary_scale', 'Salary Scale'],
  ['division', 'Division'],
  ['appointment_date', 'Appointment Date'],
  ['retirement_date', 'Retirement Date'],
  ['hr_active', 'Personnel record active'],
  ['payroll_active', 'Payroll Active'],
  ['nic', 'NIC'],
]
const statusNames = { pending: 'Pending', approved: 'Approved', rejected: 'Rejected' }
const status = computed(() => request.value?.status)
const statusLabel = computed(() => statusNames[status.value] || 'Status unavailable')
const pending = computed(() => status.value === 'pending')
const letterTypes = computed(() => {
  const types = request.value?.letterTypes ?? request.value?.letterType
  return types == null ? [] : Array.isArray(types) ? types : [types]
})
const details = computed(() => request.value?.details ?? {})
const reviewerLabel = computed(() => {
  const reviewer = request.value?.reviewer
  if (typeof reviewer?.email === 'string' && reviewer.email.includes('@')) return reviewer.email
  if (
    typeof reviewer?.full_name === 'string' &&
    /^[\p{L}\p{M} .’'-]+$/u.test(reviewer.full_name) &&
    !/^[a-f\d]{24,}$/iu.test(reviewer.full_name)
  ) {
    return formatDisplayName(reviewer.full_name)
  }
  return 'Administrator'
})
function dateDisplay(value, dateOnly = false) {
  const formatted = dateOnly ? formatDateOnly(value) : formatLocalDateTime(value)
  return formatted === '—' ? 'Not available' : formatted
}
function employeeDisplay(key) {
  const value = request.value?.employee?.[key]
  if (value == null || String(value).trim() === '' || value === '—') return 'Not available'
  if (['appointment_date', 'retirement_date'].includes(key)) return dateDisplay(value, true)
  if (key === 'full_name') return formatDisplayName(value)
  if (key === 'employee_category') return formatDisplayName(String(value).replace(/[_-]+/gu, ' '))
  return display(value)
}
function recipientLines(recipient) {
  return [
    recipient.organization_head,
    recipient.address_line_1,
    recipient.address_line_2,
    recipient.address_line_3,
  ].filter((value) => typeof value === 'string' && value.trim())
}
function display(value) {
  if (value == null || value === '') return '—'
  if (typeof value === 'boolean') return value ? 'Yes' : 'No'
  if (typeof value === 'object') return JSON.stringify(value)
  return String(value)
}
function letterLabel(type) {
  return display(typeof type === 'object' && type !== null ? type.label : type)
}
const dialog = ref(null),
  reasonInput = ref(null),
  mode = ref('preview')
const reason = ref(''),
  validation = ref(''),
  actionMessage = ref('')
let opener
async function openDialog(kind, event) {
  if (!pending.value || reviewing.value || generating.value || downloading.value) return
  if (kind === 'preview' && (!pending.value || generating.value || downloading.value)) return
  mode.value = kind
  reason.value = ''
  validation.value = ''
  actionMessage.value = ''
  opener = event.currentTarget
  const current = sequence
  const previewTask = kind === 'preview' && !documents.value.length ? generatePreview() : null
  await nextTick()
  if (current !== sequence || !dialog.value) return
  if (!dialog.value.open) dialog.value.showModal()
  if (kind === 'reject') reasonInput.value?.focus()
  if (previewTask) await previewTask
}
function textList(value) {
  return Array.isArray(value) ? value.filter((item) => typeof item === 'string' && item.trim()) : []
}
async function generatePreview() {
  if (!pending.value || generating.value || downloading.value) return
  const current = sequence,
    id = request.value.id
  clearPreview()
  generating.value = true
  try {
    const result = await generateAdminLetterPreview(id)
    if (current === sequence) {
      const fresh = await fetchAdminLetterRequest(id)
      if (current === sequence) {
        request.value = fresh
        if (fresh.status === 'pending') documents.value = result.documents
        else {
          clearPreview()
          dialog.value?.close()
        }
      }
    }
  } catch (failure) {
    if (current !== sequence) return
    previewErrorStatus.value = failure.status || 0
    const data = failure.details || {}
    missingFields.value = Array.isArray(data.missing_fields)
      ? data.missing_fields.filter((field) => field && typeof field === 'object')
      : []
    missingPlaceholders.value = textList(data.missing_placeholders)
    unresolved.value = [
      ...new Set([
        ...textList(data.unresolved_placeholders),
        ...missingFields.value
          .filter((field) => field.source === 'UNRESOLVED')
          .map((field) => field.placeholder)
          .filter((value) => typeof value === 'string'),
      ]),
    ]
    previewValidation.value = Object.values(failure.errors || {})
      .flat()
      .filter((value) => typeof value === 'string')
    const errors = {
      404: 'This letter request is no longer available.',
      409: 'The request changed or is no longer pending. Reload the request before generating a preview.',
      422: 'Required information is missing.',
    }
    previewError.value = [401, 403].includes(failure.status)
      ? failure.message
      : errors[failure.status] || 'Unable to generate letter preview.'
  } finally {
    if (current === sequence) generating.value = false
  }
}
async function openPreview(document) {
  if (downloading.value || generating.value) return
  const current = sequence,
    id = request.value.id
  downloading.value = document.preview_id
  fileError.value = ''
  try {
    const blob = await downloadAdminLetterPreview(id, document.preview_id)
    if (current !== sequence) return
    const url = URL.createObjectURL(blob)
    blobUrls.add(url)
    const link = window.document.createElement('a')
    link.href = url
    link.download = `${document.template_code.replace(/[^a-zA-Z0-9_-]/g, '_')}_preview.docx`
    window.document.body.appendChild(link)
    link.click()
    link.remove()
    const timer = setTimeout(() => {
      URL.revokeObjectURL(url)
      blobUrls.delete(url)
      revokeTimers.delete(timer)
    }, 60000)
    revokeTimers.add(timer)
  } catch (failure) {
    if (current !== sequence) return
    if (failure.status === 404) {
      documents.value = []
      releaseBlobs()
      fileError.value = 'This preview is no longer available. Generate a new preview.'
    } else
      fileError.value = [401, 403].includes(failure.status)
        ? failure.message
        : 'Unable to download the letter preview. Please try again.'
  } finally {
    if (current === sequence) downloading.value = ''
  }
}
function restoreFocus() {
  opener?.focus()
}
async function rejectRequest() {
  if (reason.value.trim().length < 3 || reason.value.trim().length > 1000) {
    validation.value = 'Enter a rejection reason between 3 and 1000 characters.'
    reasonInput.value?.focus()
    return
  }
  validation.value = ''
  await reviewRequest('reject')
}
async function reviewRequest(action) {
  if (!pending.value || reviewing.value || generating.value || downloading.value) return
  const current = sequence,
    id = request.value.id
  reviewing.value = true
  reviewError.value = ''
  reviewIssues.value = []
  reviewMissing.value = []
  actionMessage.value = ''
  try {
    if (action === 'approve') await approveAdminLetterRequest(id)
    else await rejectAdminLetterRequest(id, reason.value.trim())
    if (current === sequence) await loadRequest()
  } catch (failure) {
    if (current !== sequence) return
    reviewError.value = [401, 403].includes(failure.status)
      ? failure.message
      : failure.details?.message || failure.message || 'Unable to review the request.'
    reviewIssues.value = [
      ...new Set([
        ...textList(failure.details?.missing_placeholders),
        ...textList(failure.details?.unresolved_placeholders),
        ...Object.values(failure.errors || {})
          .flat()
          .filter((value) => typeof value === 'string'),
      ]),
    ]
    reviewMissing.value = Array.isArray(failure.details?.missing_fields)
      ? failure.details.missing_fields.filter((value) => value && typeof value === 'object')
      : []
    if (action === 'reject') actionMessage.value = reviewError.value
    if (failure.status === 409) await loadRequest()
  } finally {
    reviewing.value = false
  }
}
watch(() => route.params.id, loadRequest, { immediate: true })
onBeforeUnmount(() => {
  ++sequence
  releaseBlobs()
})
</script>

<template>
  <AdminLayout title="Letter Request Details" class="request-detail-page">
    <nav class="detail-breadcrumb" aria-label="Breadcrumb">
      <RouterLink to="/admin/dashboard">Dashboard</RouterLink><span aria-hidden="true">/</span>
      <RouterLink to="/admin/requests">Letter Requests</RouterLink><span aria-hidden="true">/</span>
      <span aria-current="page">Request Details</span>
    </nav>
    <section v-if="loading || loadError" class="admin-surface detail-body" :aria-busy="loading">
      <p v-if="loading" role="status" class="detail-note">Loading letter request…</p>
      <div v-else role="alert">
        <h2>Unable to load the letter request.</h2>
        <p class="detail-note">{{ loadError }}</p>
        <button class="detail-button" type="button" @click="loadRequest">Retry</button>
      </div>
    </section>
    <template v-if="request">
      <div class="detail-intro">
        <div>
          <p class="admin-eyebrow">ADMINISTRATOR WORKSPACE</p>
          <h2>Letter Request Details</h2>
        </div>
        <span class="detail-status" :class="statusNames[status] ? 'status-' + status : ''">{{
          statusLabel
        }}</span>
      </div>

      <section class="admin-surface detail-card summary-card" aria-labelledby="summary-title">
        <header><h2 id="summary-title">Request Summary</h2></header>
        <dl class="detail-fields summary-fields">
          <div>
            <dt>Tracking ID</dt>
            <dd>{{ display(request?.trackingId) }}</dd>
          </div>
          <div>
            <dt>Submitted Date</dt>
            <dd>{{ dateDisplay(request?.submittedDate) }}</dd>
          </div>
          <div>
            <dt>Current Status</dt>
            <dd>{{ request ? statusLabel : '—' }}</dd>
          </div>
          <div>
            <dt>Letter Type</dt>
            <dd>{{ letterTypes.length ? letterTypes.map(letterLabel).join(', ') : '—' }}</dd>
          </div>
          <div>
            <dt>Requested By / Employee</dt>
            <dd>{{ formatDisplayName(request?.employee?.full_name) }}</dd>
          </div>
          <div>
            <dt>Reviewed By</dt>
            <dd>{{ pending ? 'Awaiting review' : reviewerLabel }}</dd>
            <template v-if="!pending">
              <dt class="summary-reviewed-date">Reviewed On</dt>
              <dd>{{ dateDisplay(request.reviewedAt) }}</dd>
            </template>
          </div>
        </dl>
      </section>

      <div class="detail-grid">
        <div class="detail-column">
          <section
            v-if="status === 'approved' && request.documents.length"
            class="admin-surface detail-card"
            aria-labelledby="final-documents-title"
          >
            <header><h2 id="final-documents-title">Final Documents</h2></header>
            <div class="detail-body">
              <ApprovedLetterDocuments
                :key="request.id"
                :request-id="request.id"
                :tracking-id="request.trackingId"
                :documents="request.documents"
                actor="admin"
              />
            </div>
          </section>
          <section
            v-if="status === 'rejected'"
            class="admin-surface detail-card"
            aria-labelledby="rejected-title"
          >
            <header><h2 id="rejected-title">Rejected</h2></header>
            <p class="detail-body">
              {{ request.rejectionReason || 'No rejection reason provided.' }}
            </p>
          </section>
          <section class="admin-surface detail-card" aria-labelledby="employee-title">
            <header><h2 id="employee-title">Employee Information</h2></header>
            <dl class="detail-fields employee-fields">
              <div v-for="[key, label] in employeeFields" :key="key">
                <dt>{{ label }}</dt>
                <dd :class="{ 'unavailable-value': employeeDisplay(key) === 'Not available' }">
                  {{ employeeDisplay(key) }}
                </dd>
              </div>
            </dl>
          </section>
          <section class="admin-surface detail-card" aria-labelledby="information-title">
            <header><h2 id="information-title">Request Information</h2></header>
            <div class="detail-body">
              <h3>Requested Letter Type(s)</h3>
              <div v-if="letterTypes.length" class="letter-chips">
                <span v-for="(type, index) in letterTypes" :key="index">{{
                  letterLabel(type)
                }}</span>
              </div>
              <p v-else class="neutral-value">—</p>
              <dl class="detail-fields inline-fields">
                <div>
                  <dt>Submitted Date</dt>
                  <dd>{{ dateDisplay(request?.submittedDate) }}</dd>
                </div>
                <div>
                  <dt>Request Status</dt>
                  <dd>{{ request ? statusLabel : '—' }}</dd>
                </div>
              </dl>
              <template v-if="request.recipients?.length"
                ><h3>Approved letter recipient</h3>
                <div
                  v-for="recipient in request.recipients"
                  :key="recipient.id"
                  class="recipient-block"
                >
                  <strong>{{ recipient.name }}</strong>
                  <p class="recipient-lines">
                    <span v-for="(line, index) in recipientLines(recipient)" :key="index">{{
                      line
                    }}</span>
                  </p>
                </div></template
              >
              <h3>Request-specific information</h3>
              <dl v-if="Object.keys(details).length" class="detail-fields inline-fields">
                <div v-for="(value, key) in details" :key="key">
                  <dt>{{ key }}</dt>
                  <dd>{{ display(value) }}</dd>
                </div>
              </dl>
              <p v-else class="detail-note additional-empty">
                No additional information required for this request.
              </p>
            </div>
          </section>
          <section class="admin-surface detail-card" aria-labelledby="preparation-title">
            <header><h2 id="preparation-title">Letter Preparation</h2></header>
            <dl class="detail-fields">
              <div>
                <dt>Selected Template</dt>
                <dd>{{ letterTypes.map(letterLabel).join(', ') || '—' }}</dd>
              </div>
              <div>
                <dt>Template Version</dt>
                <dd>{{ letterTypes.map((type) => display(type.version)).join(', ') || '—' }}</dd>
              </div>
              <div>
                <dt>Missing Required Data</dt>
                <dd>
                  {{
                    previewError
                      ? previewError
                      : documents.length
                        ? 'Preview validation passed'
                        : 'Not checked yet'
                  }}
                </dd>
              </div>
              <div>
                <dt>Preview Status</dt>
                <dd>
                  {{
                    generating
                      ? 'Generating Preview...'
                      : documents.length
                        ? documents.length + ' preview document(s) available'
                        : 'No preview generated'
                  }}
                </dd>
              </div>
            </dl>
          </section>
        </div>
        <aside class="detail-column" aria-label="Request actions and activity">
          <section class="admin-surface detail-card action-card" aria-labelledby="actions-title">
            <header><h2 id="actions-title">Admin Actions</h2></header>
            <div class="detail-body">
              <button
                v-if="pending"
                class="admin-primary-button"
                type="button"
                :disabled="reviewing || generating || Boolean(downloading)"
                @click="reviewRequest('approve')"
              >
                {{ reviewing ? 'Submitting Review...' : 'Approve & Generate' }}
              </button>
              <button
                v-if="pending"
                class="detail-button"
                type="button"
                :disabled="reviewing || generating || Boolean(downloading)"
                @click="openDialog('preview', $event)"
              >
                <AdminIcon name="document" />{{
                  generating ? 'Generating Preview...' : 'Preview Letter'
                }}
              </button>
              <button
                v-if="pending"
                class="detail-button danger-button"
                type="button"
                :disabled="reviewing || generating || Boolean(downloading)"
                @click="openDialog('reject', $event)"
              >
                Reject Request
              </button>
              <div v-if="!pending" class="review-completed" :class="'review-' + status">
                <div class="review-completed-title">
                  <AdminIcon :name="status === 'approved' ? 'approved' : 'rejected'" /><strong
                    >Review completed</strong
                  >
                </div>
                <p>This letter request has already been {{ statusLabel.toLowerCase() }}.</p>
                <p class="review-completed-meta">
                  Reviewed by {{ reviewerLabel }}<span>{{ dateDisplay(request.reviewedAt) }}</span>
                </p>
              </div>
              <div v-if="reviewError" role="alert" class="preview-error">
                <p>{{ reviewError }}</p>
                <ul v-if="reviewIssues.length">
                  <li v-for="issue in reviewIssues" :key="issue">{{ issue }}</li>
                </ul>
                <dl v-if="reviewMissing.length">
                  <div v-for="(field, index) in reviewMissing" :key="index">
                    <dt>{{ field.placeholder || field.source_field || field.mapping }}</dt>
                    <dd>{{ field.source }} · {{ field.description || field.reason }}</dd>
                  </div>
                </dl>
                <button
                  class="detail-button"
                  type="button"
                  :disabled="reviewing"
                  @click="loadRequest"
                >
                  Reload Request
                </button>
              </div>
            </div>
          </section>
          <section class="admin-surface detail-card" aria-labelledby="activity-title">
            <header><h2 id="activity-title">Request Activity</h2></header>
            <div class="detail-body activity-empty">
              <span class="activity-empty-icon"><AdminIcon name="pending" /></span>
              <div>
                <h3>No activity recorded yet</h3>
                <p class="detail-note">
                  Request activity will appear here as the request progresses.
                </p>
              </div>
            </div>
          </section>
        </aside>
      </div>
    </template>

    <dialog
      ref="dialog"
      class="detail-dialog"
      aria-labelledby="detail-dialog-title"
      @close="restoreFocus"
    >
      <form v-if="mode === 'reject'" @submit.prevent="rejectRequest">
        <h2 id="detail-dialog-title">Reject Letter Request</h2>
        <label for="rejection-reason">Rejection Reason <span>(required)</span></label>
        <textarea
          id="rejection-reason"
          ref="reasonInput"
          v-model="reason"
          required
          placeholder="Enter the reason for rejecting this request"
          :aria-invalid="Boolean(validation)"
          :aria-describedby="validation ? 'reason-error' : undefined"
        ></textarea>
        <p v-if="validation" id="reason-error" class="validation-error" role="alert">
          {{ validation }}
        </p>
        <p v-if="actionMessage" class="detail-note" role="status">{{ actionMessage }}</p>
        <div class="dialog-actions">
          <button class="detail-button" type="button" :disabled="reviewing" @click="dialog.close()">
            Cancel</button
          ><button
            class="detail-button danger-button"
            type="submit"
            :disabled="reviewing || !pending"
          >
            {{ reviewing ? 'Rejecting...' : 'Reject Request' }}
          </button>
        </div>
      </form>
      <div v-else>
        <h2 id="detail-dialog-title">Letter Preview</h2>
        <p v-if="generating" class="detail-note" role="status">Generating Preview...</p>
        <div v-else-if="previewError" role="alert" class="preview-error">
          <h3>
            {{
              previewErrorStatus === 422 ? 'Cannot Generate Preview' : 'Unable to Generate Preview'
            }}
          </h3>
          <p>{{ previewError }}</p>
          <template v-if="unresolved.length"
            ><p>This template is not fully configured yet.</p>
            <ul>
              <li v-for="placeholder in unresolved" :key="placeholder">{{ placeholder }}</li>
            </ul></template
          >
          <dl v-if="missingFields.length" class="detail-fields preview-missing">
            <div v-for="(field, index) in missingFields" :key="index">
              <dt>
                {{
                  field.placeholder || field.source_field || field.mapping || 'Required information'
                }}
              </dt>
              <dd v-if="field.template_code">Template: {{ field.template_code }}</dd>
              <dd v-if="field.source">Source: {{ field.source }}</dd>
              <dd v-if="field.description || field.reason">
                {{ field.description || field.reason }}
              </dd>
              <dd v-if="field.source_field || field.mapping">
                {{ field.source_field || field.mapping }}
              </dd>
            </div>
          </dl>
          <ul v-if="missingPlaceholders.length">
            <li v-for="placeholder in missingPlaceholders" :key="placeholder">{{ placeholder }}</li>
          </ul>
          <ul v-if="previewValidation.length">
            <li v-for="(message, index) in previewValidation" :key="index">{{ message }}</li>
          </ul>
          <button
            v-if="[0, 500, 502, 503, 504].includes(previewErrorStatus)"
            class="detail-button"
            type="button"
            @click="generatePreview"
          >
            Retry
          </button>
          <button
            v-if="previewErrorStatus === 409"
            class="detail-button"
            type="button"
            @click="loadRequest"
          >
            Reload Request
          </button>
        </div>
        <div v-else-if="documents.length" class="preview-documents">
          <p class="detail-note">
            Download the DOCX preview to open it in your document application.
          </p>
          <article
            v-for="document in documents"
            :key="document.preview_id"
            class="preview-document"
          >
            <h3>{{ document.template_name }}</h3>
            <p class="detail-note">
              {{ document.template_code }} · {{ document.format.toUpperCase() }}
            </p>
            <button
              class="detail-button"
              type="button"
              :disabled="Boolean(downloading)"
              @click="openPreview(document)"
            >
              {{ downloading === document.preview_id ? 'Downloading...' : 'Open DOCX Preview' }}
            </button>
          </article>
        </div>
        <p v-if="fileError" class="validation-error" role="alert">{{ fileError }}</p>
        <div v-if="!generating && !previewError && !documents.length" class="detail-note">
          No current preview is available.
        </div>
        <button
          v-if="pending && !generating && !previewError"
          class="detail-button"
          type="button"
          :disabled="Boolean(downloading)"
          @click="generatePreview"
        >
          {{ documents.length ? 'Regenerate Preview' : 'Generate Preview' }}
        </button>
        <div class="dialog-actions">
          <button class="detail-button" type="button" autofocus @click="dialog.close()">
            Close
          </button>
        </div>
      </div>
    </dialog>
  </AdminLayout>
</template>

<style scoped>
.detail-breadcrumb {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  font-size: 12.5px;
  color: var(--text-secondary);
  margin-bottom: 22px;
}
.detail-breadcrumb a {
  color: var(--blue-600);
}
.detail-intro {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 20px;
  margin-bottom: 26px;
}
.detail-intro h2 {
  margin: 0;
  font-size: 34px;
  font-weight: 750;
  line-height: 1.15;
  letter-spacing: -0.025em;
}
.detail-status {
  padding: 8px 14px;
  border: 1px solid #c7d5e0;
  border-radius: 20px;
  background: #f1f6fa;
  font-size: 12px;
  font-weight: 600;
  white-space: nowrap;
}
.status-pending {
  background: #fff1cc;
  color: #926a06;
  border-color: #e2c96f;
}
.status-approved {
  background: #dff3e8;
  color: #1f7a57;
  border-color: #a9d8be;
}
.status-rejected {
  background: #fbe5e8;
  color: #be4050;
  border-color: #e6b0b9;
}
.detail-card {
  border: 1px solid #d2e0ea;
  border-radius: 15px;
  background: #ffffff;
  box-shadow: 0 4px 14px rgba(15, 23, 42, 0.035);
  min-width: 0;
}
.detail-card header {
  padding: 20px 24px;
  background: #dceaf3;
  border-bottom: 1px solid #b9cedb;
}
.detail-card header h2 {
  margin: 0;
  font-size: 22px;
  font-weight: 700;
  line-height: 1.25;
}
.summary-card {
  margin-bottom: 24px;
}
.detail-grid {
  display: grid;
  grid-template-columns: minmax(0, 2.33fr) minmax(270px, 1fr);
  gap: 22px;
  align-items: start;
}
.detail-column {
  display: grid;
  gap: 22px;
  min-width: 0;
}
.detail-fields {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 18px 24px;
  margin: 0;
  padding: 22px 24px;
}
.summary-fields {
  grid-template-columns: repeat(3, minmax(0, 1fr));
}
.summary-fields .summary-reviewed-date {
  margin-top: 12px;
}
.detail-fields dt,
.detail-body h3 {
  font-size: 13px;
  font-weight: 700;
  line-height: 1.4;
  margin: 0 0 7px;
}
.detail-fields dd {
  margin: 0;
  font-size: 14px;
  line-height: 1.5;
  overflow-wrap: anywhere;
  font-variant-numeric: tabular-nums;
  font-weight: 500;
}
.detail-fields > div {
  min-width: 0;
}
.employee-fields {
  grid-template-columns: repeat(3, minmax(0, 1fr));
}
.detail-body {
  padding: 22px 24px;
  margin: 0;
}
.inline-fields {
  padding: 22px 0;
}
.detail-note {
  font-size: 13px;
  line-height: 1.5;
  color: var(--text-secondary);
}
.neutral-value {
  margin: 0;
}
.letter-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.letter-chips span {
  padding: 5px 10px;
  border: 1px solid #b8d8e8;
  border-radius: 9px;
  background: #eaf6fc;
  color: #075985;
  font-size: 13px;
}
.recipient-block {
  padding: 14px 16px;
  margin: 10px 0 18px;
  border: 1px solid #d6e3ec;
  border-radius: 10px;
  background: #f8fbfe;
  font-family: 'Noto Sans Sinhala', 'Iskoola Pota', 'Nirmala UI', sans-serif;
  font-size: 15px;
  line-height: 1.85;
  overflow-wrap: anywhere;
}
.recipient-block strong {
  font-weight: 600;
}
.recipient-lines {
  margin: 4px 0 0;
}
.recipient-lines span {
  display: block;
}
.additional-empty {
  margin: 0;
}
.review-completed {
  padding: 15px;
  border: 1px solid #c9e4d7;
  border-radius: 11px;
  background: #f0f8f3;
  color: #256447;
  overflow-wrap: anywhere;
}
.review-rejected {
  border-color: #ecd0d5;
  background: #fff5f6;
  color: #943b4c;
}
.review-completed-title {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 15px;
}
.review-completed p {
  margin: 10px 0 0;
  font-size: 14px;
  line-height: 1.6;
}
.review-completed .review-completed-meta {
  border-top: 1px solid currentColor;
  border-color: #d9e6de;
  padding-top: 10px;
  font-size: 13px;
}
.review-rejected .review-completed-meta {
  border-color: #ecd0d5;
}
.review-completed-meta span {
  display: block;
  margin-top: 3px;
}
.activity-empty {
  display: flex;
  align-items: flex-start;
  gap: 12px;
}
.activity-empty-icon {
  display: grid;
  place-items: center;
  flex-shrink: 0;
  width: 34px;
  height: 34px;
  border-radius: 10px;
  background: #eaf6fc;
  color: #146f99;
}
.activity-empty h3 {
  font-size: 14px;
  margin: 0 0 6px;
  line-height: 1.5;
}
.activity-empty p {
  margin: 0;
}
:global(#app .request-detail-page) {
  --page-background: #f4f8fc;
}
:global(#app .request-detail-page .detail-card header h2) {
  font-size: 20px;
  line-height: 1.4;
  color: #102a43;
}
:global(#app .request-detail-page .detail-fields dt) {
  font-size: 13px;
  font-weight: 600;
  color: #526d82;
}
:global(#app .request-detail-page .detail-fields dd.unavailable-value) {
  color: #62788b;
  font-size: 14px;
  font-weight: 400;
}
.request-detail-page :deep(.final-document) {
  padding: 18px;
  background: #f8fbfe;
  border-color: #d6e3ec;
}
.request-detail-page :deep(.final-document h3) {
  font-size: 16px;
  font-weight: 700;
  color: #102a43;
  line-height: 1.5;
  overflow-wrap: anywhere;
}
.request-detail-page :deep(.document-note) {
  margin: 6px 0 14px;
}
.request-detail-page :deep(.document-actions button) {
  background: #ffffff;
  border-color: #b8cad9;
  color: #075985;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  transition:
    background 150ms ease,
    border-color 150ms ease;
}
.request-detail-page :deep(.document-actions button:first-child) {
  background: #eaf6fc;
  border-color: #7cc4e8;
  color: #0369a1;
}
.request-detail-page :deep(.document-actions button:hover:not(:disabled)) {
  background: #e0f0fa;
  border-color: #65b3db;
}
.request-detail-page :deep(.document-actions svg) {
  width: 17px;
  height: 17px;
}
@media (min-width: 1001px) and (max-width: 1350px) {
  .employee-fields {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
.action-card .detail-body {
  display: grid;
  gap: 12px;
}
.action-card .detail-note {
  margin: 4px 0 0;
}
.detail-button {
  display: inline-flex;
  justify-content: center;
  align-items: center;
  gap: 10px;
  min-height: 44px;
  padding: 10px 16px;
  border: 1px solid #bfd0dc;
  border-radius: 12px;
  background: white;
  color: var(--blue-600);
  font-size: 13px;
  font-weight: 600;
}
.detail-button:hover:not(:disabled) {
  background: #eaf3f8;
  border-color: #88a8be;
}
.danger-button {
  color: #a43f52;
  border-color: #e6b0b9;
}
.danger-button:hover:not(:disabled) {
  background: #fbe5e8;
  border-color: #ce4c5b;
}
.detail-button:disabled,
.action-card .admin-primary-button:disabled {
  cursor: not-allowed;
}
.detail-dialog {
  width: min(540px, calc(100% - 32px));
  max-height: calc(100dvh - 48px);
  overflow: auto;
  padding: 28px;
  border: 1px solid #b7ccd9;
  border-radius: 16px;
  color: var(--text-primary);
  box-shadow: var(--card-shadow);
}
.detail-dialog::backdrop {
  background: rgba(8, 39, 71, 0.45);
}
.detail-dialog h2 {
  margin: 0 0 20px;
  font-size: 22px;
}
.detail-dialog label {
  display: block;
  font-size: 13px;
  font-weight: 700;
  margin-bottom: 9px;
}
.detail-dialog label span {
  font-weight: 400;
  color: var(--text-secondary);
}
.detail-dialog textarea {
  width: 100%;
  min-height: 130px;
  resize: vertical;
  padding: 12px;
  border: 1px solid #bfd0dc;
  border-radius: 12px;
  font: inherit;
  font-size: 14px;
}
.detail-dialog textarea:focus {
  outline: 3px solid rgba(23, 105, 170, 0.12);
  border-color: #5f95b9;
}
.dialog-actions {
  display: flex;
  justify-content: flex-end;
  flex-wrap: wrap;
  gap: 12px;
  margin-top: 24px;
}
.validation-error {
  color: #a43f52;
  font-size: 13px;
}
.preview-documents {
  display: grid;
  gap: 16px;
  margin-bottom: 20px;
}
.preview-document {
  padding: 16px;
  border: 1px solid #bfd0dc;
  border-radius: 12px;
  background: #f3f7fa;
}
.preview-document h3,
.preview-error h3 {
  margin: 0 0 8px;
  font-size: 15px;
}
.preview-missing {
  grid-template-columns: minmax(0, 1fr);
  padding: 12px 0;
  gap: 14px;
}
.preview-error {
  font-size: 13px;
  line-height: 1.5;
  overflow-wrap: anywhere;
}
@media (max-width: 1200px) {
  .detail-grid {
    grid-template-columns: minmax(0, 1fr);
  }
  .detail-intro h2 {
    font-size: 30px;
  }
}
@media (max-width: 640px) {
  .detail-intro {
    align-items: flex-start;
    flex-direction: column;
  }
  .detail-intro h2 {
    font-size: 26px;
  }
  .detail-fields,
  .summary-fields {
    grid-template-columns: minmax(0, 1fr);
  }
  .detail-card header,
  .detail-body,
  .detail-fields {
    padding: 20px;
  }
  .inline-fields {
    padding: 20px 0;
  }
  .detail-card header h2 {
    font-size: 20px;
  }
}
</style>
