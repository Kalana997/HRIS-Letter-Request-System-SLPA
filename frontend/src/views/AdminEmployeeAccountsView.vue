<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import AdminLayout from '@/components/admin/AdminLayout.vue'
import AdminIcon from '@/components/admin/AdminIcon.vue'
import {
  listEmployeeAccounts,
  listLetterTemplates,
  assignEmployeeTemplates,
  getEmployeeAccount,
  reviewEmployeeAccount,
  getEmployeePhoto,
  updateEmployeeAccount,
} from '@/services/employeeAccounts'
import { registrationSections, normalizeRegistrationField } from '@/services/employeeRegistration'
const editing = ref(false), editDetails = ref({}), editErrors = ref({})
const editableSections = registrationSections.filter((section) => section.title !== 'Login details')
function startEditing() {
  editDetails.value = Object.fromEntries(editableSections.flatMap((section) => section.fields).map((field) => [field.key, selected.value.employee?.[field.key] || '']))
  editErrors.value = {}
  editing.value = true
}
async function saveDetails() {
  if (busy.value) return
  busy.value = true
  editErrors.value = {}
  error.value = ''
  try {
    const details = Object.fromEntries(Object.entries(editDetails.value).map(([key, value]) => [key, normalizeRegistrationField(key, value)]))
    const result = await updateEmployeeAccount(selected.value.id, { ...details, account_revision: selected.value.account_revision })
    selected.value = result.data
    const existingAssignments = result.data.template_ids || []
    assignedIds.value = [...(result.data.approval_status === 'pending' && !existingAssignments.length
      ? result.data.suggested_template_ids || [] : existingAssignments)]
    editing.value = false
    message.value = result.message
    await load(meta.value?.current_page || 1)
  } catch (failure) {
    editErrors.value = failure.errors || {}
    error.value = Object.values(editErrors.value).flat().join(' ') || failure.message
  } finally {
    busy.value = false
  }
}
const route = useRoute()
const rows = ref([]),
  meta = ref(null),
  status = ref('pending'),
  selected = ref(null),
  photo = ref('')
const templateCatalogue = ref([]),
  assignedIds = ref([]),
  templateError = ref(''),
  templatesLoading = ref(true)
const compatibleTemplates = computed(() =>
  templateCatalogue.value.filter(
    (template) =>
      template.is_active &&
      (template.employee_category === '*' ||
        template.employee_category?.toLowerCase() ===
          selected.value?.employee?.employee_category?.toLowerCase()),
  ),
)
async function loadTemplates() {
  templatesLoading.value = true
  templateError.value = ''
  try {
    templateCatalogue.value = (await listLetterTemplates()).data
  } catch (failure) {
    templateError.value = failure.message
  } finally {
    templatesLoading.value = false
  }
}
onMounted(loadTemplates)
async function saveTemplates() {
  if (!selected.value || busy.value) return
  busy.value = true
  error.value = ''
  try {
    const result = await assignEmployeeTemplates(selected.value.id, assignedIds.value)
    selected.value = result.data
    message.value = result.message
  } catch (failure) {
    error.value =
      Object.values(failure.errors || {})
        .flat()
        .join(' ') || failure.message
  } finally {
    busy.value = false
  }
}
const detailLoading = ref(false)
const loading = ref(false),
  busy = ref(false),
  error = ref(''),
  message = ref(''),
  reason = ref(''),
  rejectionOpen = ref(false)
let listSequence = 0,
  detailSequence = 0,
  disposed = false
const labels = {
  full_name: 'Name in English',
  full_name_si: 'Name in Sinhala',
  emp_no: 'Employee number',
  gender: 'Gender',
  service_no: 'Service number',
  employee_category: 'Category',
  requested_letter_variant: 'Requested letter variant',
  preferred_letter_language: 'Letter language',
  designation: 'Position in English',
  designation_si: 'Position in Sinhala',
  appointment_date: 'Appointment date',
  retirement_date: 'Retirement date',
  english_pronoun: 'English pronouns',
  sinhala_honorific: 'Sinhala honorific',
  executive_grade: 'Executive grade',
  epf_no: 'EPF number',
}
const visibleLabels = computed(() =>
  Object.fromEntries(
    Object.entries(labels).filter(
      ([key]) => !['epf_no', 'executive_grade'].includes(key) || selected.value?.employee?.[key],
    ),
  ),
)
function clearPhoto() {
  if (photo.value) URL.revokeObjectURL(photo.value)
  photo.value = ''
}
async function load(page = 1) {
  const sequence = ++listSequence
  loading.value = true
  error.value = ''
  try {
    const result = await listEmployeeAccounts({ status: status.value, page })
    if (disposed || sequence !== listSequence) return
    if (result.meta.current_page > result.meta.last_page) return await load(result.meta.last_page)
    rows.value = result.data
    meta.value = result.meta
  } catch (failure) {
    if (!disposed && sequence === listSequence) error.value = failure.message
  } finally {
    if (sequence === listSequence) loading.value = false
  }
}
async function open(id) {
  if (busy.value) return
  editing.value = false
  const sequence = ++detailSequence
  detailLoading.value = true
  selected.value = null
  clearPhoto()
  reason.value = ''
  rejectionOpen.value = false
  error.value = ''
  try {
    const result = await getEmployeeAccount(id)
    if (disposed || sequence !== detailSequence) return
    selected.value = result.data
    const existingAssignments = result.data.template_ids || []
    assignedIds.value = [
      ...(result.data.approval_status === 'pending' && !existingAssignments.length
        ? result.data.suggested_template_ids || []
        : existingAssignments),
    ]
    if (result.data.employee?.has_photo) {
      const blob = await getEmployeePhoto(id)
      if (!disposed && sequence === detailSequence) photo.value = URL.createObjectURL(blob)
    }
  } catch (failure) {
    if (!disposed && sequence === detailSequence) error.value = failure.message
  } finally {
    if (!disposed && sequence === detailSequence) detailLoading.value = false
  }
}
async function review(approve) {
  if (busy.value || selected.value?.approval_status !== 'pending') return
  if (!approve && reason.value.trim().length < 5) {
    error.value = 'Enter a rejection reason of at least 5 characters.'
    return
  }
  busy.value = true
  error.value = ''
  message.value = ''
  const accountId = selected.value.id
  try {
    const result = await reviewEmployeeAccount(
      accountId,
      approve,
      reason.value.trim(),
      assignedIds.value,
      selected.value.account_revision,
    )
    if (disposed) return
    selected.value = result.data
    message.value = result.message
    rejectionOpen.value = false
    await load(meta.value?.current_page || 1)
  } catch (failure) {
    if (!disposed) {
      error.value =
        Object.values(failure.errors || {})
          .flat()
          .join(' ') || failure.message
      if (failure.status === 409) {
        busy.value = false
        await open(accountId)
        error.value = failure.message
      }
    }
  } finally {
    busy.value = false
  }
}
watch(
  status,
  () => {
    selected.value = null
    editing.value = false
    ++detailSequence
    detailLoading.value = false
    clearPhoto()
    load()
  },
  { immediate: true },
)
watch(
  () => route.query.account,
  (id) => {
    if (typeof id === 'string') open(id)
  },
  { immediate: true },
)
onBeforeUnmount(() => {
  disposed = true
  ++listSequence
  ++detailSequence
  clearPhoto()
})
</script>
<template>
  <AdminLayout title="Employee accounts">
    <section class="admin-section-intro">
      <p class="admin-eyebrow">ACCOUNT REVIEW</p>
      <h2>Employee account approvals</h2>
      <p>Review employee information before allowing access to service letter requests.</p>
    </section>
    <p v-if="message" class="account-feedback" role="status">{{ message }}</p>
    <p v-if="error" class="account-error" role="alert">{{ error }}</p>
    <div class="account-workspace">
      <section class="admin-surface account-list" :aria-busy="loading">
        <div class="account-toolbar">
          <label for="account-status">Applications</label
          ><select id="account-status" v-model="status" :disabled="busy">
            <option value="pending">Pending approval</option>
            <option value="approved">Approved</option>
            <option value="rejected">Rejected</option></select
          ><button
            type="button"
            class="admin-text-link"
            :disabled="loading || busy"
            @click="load()"
          >
            Refresh
          </button>
        </div>
        <p v-if="loading" role="status">Loading employee accounts…</p>
        <div v-else-if="!rows.length && !error" class="account-empty-state">
          <span class="admin-empty-icon"
            ><AdminIcon :name="status === 'pending' ? 'approved' : 'employees'"
          /></span>
          <h3>
            {{
              status === 'pending' ? 'No applications awaiting review' : `No ${status} applications`
            }}
          </h3>
          <p>
            {{
              status === 'pending'
                ? 'New employee registrations will appear here when they are ready for review.'
                : 'Choose another application status to view other employee accounts.'
            }}
          </p>
        </div>
        <ul v-else class="account-rows">
          <li v-for="row in rows" :key="row.id">
            <button
              type="button"
              :disabled="busy"
              :class="{ selected: selected?.id === row.id }"
              :aria-pressed="selected?.id === row.id"
              @click="open(row.id)"
            >
              <strong>{{ row.employee?.full_name || row.employee?.emp_no || 'Employee' }}</strong
              ><span
                >{{ row.employee?.emp_no || 'Employee number unavailable' }} ·
                {{ row.employee?.designation || 'Position unavailable' }}</span
              ><small :class="row.approval_status">{{ row.approval_status }}</small>
            </button>
          </li>
        </ul>
        <div v-if="meta && !loading && !error && meta.total > 0" class="account-pagination">
          <span
            >{{ meta.total }} application{{ meta.total === 1 ? '' : 's'
            }}<template v-if="meta.last_page > 1">
              &middot; Page {{ meta.current_page }} of {{ meta.last_page }}</template
            ></span
          >
          <nav v-if="meta.last_page > 1" aria-label="Application pages">
            <button
              type="button"
              :disabled="busy || meta.current_page <= 1"
              @click="load(meta.current_page - 1)"
            >
              Previous
            </button>
            <button
              type="button"
              :disabled="busy || meta.current_page >= meta.last_page"
              @click="load(meta.current_page + 1)"
            >
              Next
            </button>
          </nav>
        </div>
      </section>
      <section
        class="admin-surface account-detail"
        aria-label="Application details"
        :aria-busy="detailLoading"
      >
        <template v-if="selected">
          <div class="account-identity">
            <img v-if="photo" :src="photo" alt="Employee profile" class="account-photo" />
            <div>
              <p class="identity-caption">EMPLOYEE APPLICATION</p>
              <h3>{{ selected.employee?.full_name || selected.employee?.emp_no || 'Employee' }}</h3>
              <span class="account-state" :class="selected.approval_status">{{
                selected.approval_status === 'pending'
                  ? 'Pending approval'
                  : selected.approval_status
              }}</span>
            </div>
          </div>
          <button v-if="selected.approval_status === 'pending' && !editing" type="button" class="detail-button account-edit-button" :disabled="busy" @click="startEditing"><AdminIcon name="edit" />Edit details</button>
          <form v-if="editing" class="application-edit-form" @submit.prevent="saveDetails">
            <fieldset v-for="section in editableSections" :key="section.title" :disabled="busy">
              <legend>{{ section.title }}</legend>
              <template v-for="field in section.fields" :key="field.key">
                <label v-if="!field.executiveOnly || editDetails.employee_category === 'executive'" :for="`edit-${field.key}`">
                  {{ field.label }}
                  <select v-if="field.options" :id="`edit-${field.key}`" v-model="editDetails[field.key]" required>
                    <option value="" disabled>Select {{ field.label.toLowerCase() }}</option>
                    <option v-for="[value, label] in field.options" :key="value" :value="value">{{ label }}</option>
                  </select>
                  <input v-else :id="`edit-${field.key}`" v-model="editDetails[field.key]" :type="field.type || 'text'" :maxlength="field.max" :lang="field.lang" required />
                  <span v-if="editErrors[field.key]" class="account-error">{{ editErrors[field.key].join(' ') }}</span>
                </label>
              </template>
            </fieldset>
            <div class="account-actions"><button class="admin-primary-button" type="submit" :disabled="busy">{{ busy ? 'Saving...' : 'Save corrections' }}</button><button class="detail-button" type="button" :disabled="busy" @click="editing = false">Cancel</button></div>
          </form>
          <dl v-else class="account-facts">
            <dt>Email</dt>
            <dd>{{ selected.email }}</dd>
            <template v-for="(label, key) in visibleLabels" :key="key"
              ><dt>{{ label }}</dt>
              <dd>{{ key === 'gender' ? ({ male: 'Male', female: 'Female' }[selected.employee?.gender] || 'Not provided') : (selected.employee?.[key] === 'Both' ? 'English and Sinhala' : selected.employee?.[key] || 'Not provided') }}</dd></template
            >
            <dt>Reviewed</dt>
            <dd>
              {{
                selected.reviewed_at
                  ? new Date(selected.reviewed_at).toLocaleString()
                  : 'Not reviewed'
              }}
            </dd>
          </dl>
          <p v-if="selected.rejection_reason" class="account-error">
            Rejection reason: {{ selected.rejection_reason }}
          </p>
          <section v-if="!editing" class="employee-template-access" aria-labelledby="employee-templates-title">
            <h3 id="employee-templates-title">Assigned letter templates</h3>
            <p class="account-review-note">
              Select the letters this employee can request.
            </p>
            <p
              v-if="
                selected.approval_status === 'pending' && selected.suggested_template_ids?.length
              "
              class="account-feedback"
            >
              Suggested templates selected. Confirm eligibility before approval.
            </p>
            <p
              v-else-if="
                selected.employee?.requested_letter_variant &&
                selected.approval_status === 'pending'
              "
              class="account-review-note"
            >
              No active template matches this preference. Choose an appropriate compatible template
              manually or register it in Letter Templates.
            </p>
            <p v-if="templatesLoading" role="status">Loading templates...</p>
            <p v-else-if="templateError" role="alert">
              {{ templateError }}
              <button type="button" class="admin-text-link" @click="loadTemplates">Retry</button>
            </p>
            <div v-else class="assignment-options">
              <label v-for="template in compatibleTemplates" :key="template.id">
                <input
                  v-model="assignedIds"
                  type="checkbox"
                  :value="template.id"
                  :disabled="busy"
                />
                <span
                  ><strong>{{ template.template_name }}</strong
                  ><small>{{ template.language }} &middot; {{ template.letter_type }}</small></span
                >
              </label>
              <p v-if="!compatibleTemplates.length">
                No compatible templates are available. Add templates in Letter Templates first.
              </p>
            </div>
            <p>
              {{ assignedIds.length }} template{{ assignedIds.length === 1 ? '' : 's' }} selected.
              No selection means no letter-request access.
            </p>
            <button
              v-if="selected.approval_status !== 'pending'"
              class="detail-button"
              type="button"
              :disabled="busy || templatesLoading || Boolean(templateError)"
              @click="saveTemplates"
            >
              {{ busy ? 'Saving...' : 'Save template access' }}
            </button>
          </section>
          <template v-if="selected.approval_status === 'pending' && !editing"
            ><p class="account-review-note">
              Review details and template access before approving.
            </p>
            <div class="account-actions">
              <button
                type="button"
                class="admin-primary-button"
                :disabled="busy || templatesLoading || Boolean(templateError)"
                @click="review(true)"
              >
                {{ busy ? 'Saving…' : 'Approve account' }}</button
              ><button
                type="button"
                class="reject-button"
                :disabled="busy"
                @click="rejectionOpen = !rejectionOpen"
              >
                Reject account
              </button>
            </div>
            <form v-if="rejectionOpen" class="rejection-form" @submit.prevent="review(false)">
              <label for="rejection-reason">Reason shown to the employee</label
              ><textarea
                id="rejection-reason"
                v-model="reason"
                required
                minlength="5"
                maxlength="1000"
                rows="4"
                :disabled="busy"
                placeholder="Explain which details need correcting."
              /><button class="reject-button" type="submit" :disabled="busy">
                Confirm rejection
              </button>
            </form>
          </template>
        </template>
        <div v-else class="account-empty-state account-detail-placeholder">
          <span class="admin-empty-icon"><AdminIcon name="employees" /></span>
          <h3>{{ detailLoading ? 'Loading application' : 'Application details' }}</h3>
          <p v-if="detailLoading" role="status">
            Retrieving employee information and profile photo...
          </p>
          <p v-else>
            Select an application from the list to review employee information, check the profile
            photo, and approve or reject access.
          </p>
        </div>
      </section>
    </div>
  </AdminLayout>
</template>
<style scoped>
.application-edit-form fieldset { border: 1px solid #dbe4ef; border-radius: 10px; margin: 16px 0; padding: 16px; display: grid; gap: 14px; }
.application-edit-form label { display: grid; gap: 7px; }
.application-edit-form input, .application-edit-form select { width: 100%; min-width: 0; padding: 10px; border: 1px solid #bac8d7; border-radius: 8px; font: inherit; color: #203750; background: #fff; }
.account-workspace {
  display: grid;
  grid-template-columns: minmax(260px, 0.85fr) minmax(340px, 1.5fr);
  gap: 24px;
  align-items: start;
}
.account-list,
.account-detail {
  padding: 22px;
  min-width: 0;
  color: #203750;
}
.account-toolbar,
.account-actions,
.account-pagination {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 12px;
}
.account-list {
  position: sticky;
  top: 0;
}
.account-detail {
  overflow: visible;
}
.account-identity {
  display: flex;
  align-items: center;
  gap: 16px;
  padding-bottom: 20px;
  margin-bottom: 20px;
  border-bottom: 1px solid #e7edf4;
}
.account-identity h3 {
  font-size: 19px;
  letter-spacing: -0.025em;
  margin: 0 0 10px;
}
.account-identity > div {
  min-width: 0;
}
.account-identity h3 {
  overflow-wrap: anywhere;
}
.identity-caption {
  font-size: 9px;
  color: #6d8196;
  letter-spacing: 0.12em;
  margin: 0 0 8px;
}
.account-state {
  display: inline-block;
  padding: 5px 9px;
  border-radius: 20px;
  background: #fff5dd;
  color: #886415;
  font-size: 10px;
  font-weight: 600;
}
.account-state.approved,
.account-rows .approved {
  color: #216f4b;
  background: #eaf7ef;
}
.account-state.rejected,
.account-rows .rejected {
  color: #a03b50;
  background: #fceef1;
}
.account-rows small {
  align-self: flex-start;
  padding: 4px 8px;
  border-radius: 5px;
  background: #fff5dd;
  font-size: 10px;
}
.account-actions {
  position: static;
  z-index: 1;
  padding: 14px 0;
  margin-top: 12px;
  background: #fff;
  border-top: 1px solid #e7edf4;
  box-shadow: none;
}
.account-toolbar {
  margin-bottom: 20px;
}
label {
  color: #203750;
  font-size: 14px;
  margin: 0;
}
select,
textarea {
  border: 1px solid #bac8d7;
  background: #fff;
  color: #203750;
  padding: 10px;
  border-radius: 8px;
  font: inherit;
}
.account-rows {
  list-style: none;
  padding: 0;
  margin: 0;
}
.account-rows button {
  display: flex;
  flex-direction: column;
  gap: 7px;
  width: 100%;
  padding: 16px;
  margin-bottom: 10px;
  border: 1px solid #dbe4ef;
  border-radius: 10px;
  background: #fff;
  color: #203750;
  text-align: left;
}
.account-rows button.selected {
  background: #edf5fd;
  border-color: #6394c0;
}
.account-rows span {
  font-size: 13px;
}
.account-rows small,
.account-state {
  color: #725613;
  text-transform: capitalize;
}
dl {
  display: grid;
  grid-template-columns: minmax(110px, 0.8fr) minmax(0, 1.2fr);
  gap: 0 18px;
  font-size: 13px;
}
dt {
  color: #64748b;
  padding: 11px 0;
  border-bottom: 1px solid #f0f3f7;
}
dd {
  margin: 0;
  overflow-wrap: anywhere;
  white-space: pre-wrap;
  padding: 11px 0;
  border-bottom: 1px solid #f0f3f7;
  line-height: 1.5;
}
.account-photo {
  width: 64px;
  height: 72px;
  object-fit: cover;
  border-radius: 12px;
}
.account-pagination {
  margin-top: 20px;
  font-size: 11px;
}
.account-pagination button,
.reject-button {
  padding: 10px 14px;
  border-radius: 8px;
  border: 1px solid #b7c7d8;
  background: #fff;
  color: #203750;
}
.reject-button {
  color: #9a263b;
  border-color: #d8a2ad;
}
.rejection-form {
  display: grid;
  gap: 12px;
  margin-top: 20px;
}
textarea {
  width: 100%;
  resize: vertical;
}
.account-error {
  padding: 12px;
  border-radius: 8px;
  background: #fff0f2;
  color: #9a263b;
  white-space: pre-wrap;
}
.account-feedback {
  padding: 14px;
  background: #eaf7ef;
  color: #22623c;
  border-radius: 8px;
}
.account-review-note {
  margin-top: 24px;
  font-size: 13px;
  color: #64748b;
}
@media (max-width: 1050px) {
  .account-list {
    position: static;
  }
  .account-workspace {
    grid-template-columns: 1fr;
  }
}
</style>
