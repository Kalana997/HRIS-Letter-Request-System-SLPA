<script setup>
import { computed, reactive, ref, watch, onBeforeUnmount } from 'vue'
import { useAuthStore } from '@/stores/auth'
import { missingRequestFields, requestDetailGroups, summarizeLetterRequest } from '@/services/letterRequestSummary'
import {
  submitEmployeeLetterRequest,
  getSelectedTemplateRequirements,
} from '@/services/employeeLetterRequests'
const props = defineProps({
  letterTypes: { type: Array, default: () => [] },
  loading: Boolean,
  error: { type: String, default: '' },
})
defineEmits(['retry'])
const auth = useAuthStore(),
  selectedIds = ref([]),
  values = reactive({}),
  recipientIds = reactive({}),
  message = ref('')
const submitting = ref(false),
  submittedRequest = ref(null),
  validationMessages = ref([])
const selected = computed(() =>
  props.letterTypes.filter((type) => selectedIds.value.includes(type.id)),
)
watch(
  () => props.letterTypes,
  (types) => {
    const available = new Set(types.map((type) => type.id))
    selectedIds.value = selectedIds.value.filter((id) => available.has(id))
    message.value = ''
  },
)
const requirements = ref(null),
  requirementsLoading = ref(false),
  requirementsError = ref('')
let requirementsSequence = 0
const fields = computed(() =>
  (requirements.value?.required_fields || []).map((field) => ({
    ...field,
    type: field.input_type,
  })),
)
const detailGroups = computed(() => requestDetailGroups(requirements.value).map(template => ({
  ...template,
  briefDetails: summarizeLetterRequest({ templates: [template] }, values).employee,
})))
const missingFields = computed(() => missingRequestFields(requirements.value, values))
const profileIssues = computed(() =>
  (requirements.value?.configuration_gaps || []).filter((gap) => gap.source === 'EMPLOYEE_DATA'),
)
const administratorConfigurationBlocked = computed(() =>
  Boolean(
    requirements.value?.configuration_ready === false ||
    requirements.value?.unresolved_placeholders?.length ||
    (requirements.value?.configuration_gaps || []).some((gap) => gap.source !== 'EMPLOYEE_DATA'),
  ),
)
const configurationBlocked = computed(
  () => administratorConfigurationBlocked.value || profileIssues.value.length > 0,
)
const recipientSelectionMissing = computed(() =>
  (requirements.value?.templates || []).some((template) => template.recipient?.selection_required),
)
const disabledReason = computed(() => {
  if (!selectedIds.value.length) return 'Choose at least one assigned letter template.'
  if (requirementsLoading.value) return 'Checking the selected letter configuration...'
  if (requirementsError.value || !requirements.value)
    return 'Reload the letter details before submitting.'
  if (administratorConfigurationBlocked.value)
    return 'This letter is temporarily unavailable. Please contact your administrator.'
  if (profileIssues.value.length)
    return `The administrator must complete these approved employee details: ${profileIssues.value.map((gap) => gap.source_field || gap.placeholder).join(', ')}.`
  if (recipientSelectionMissing.value) return 'Select the approved recipient for each letter.'
  if (missingFields.value.length)
    return `Complete the required information: ${missingFields.value.map((field) => field.label).join(', ')}.`
  return ''
})
async function loadRequirements() {
  const ids = [...selectedIds.value]
  const current = ++requirementsSequence
  requirements.value = null
  requirementsError.value = ''
  requirementsLoading.value = ids.length > 0
  if (!ids.length) {
    requirements.value = null
    return
  }
  try {
    const result = await getSelectedTemplateRequirements(
      ids,
      Object.fromEntries(
        Object.entries(recipientIds).filter(([id, value]) => ids.includes(id) && value),
      ),
    )
    if (current === requirementsSequence) requirements.value = result
  } catch (failure) {
    if (current === requirementsSequence)
      requirementsError.value =
        Object.values(failure.errors || {})
          .flat()
          .filter((value) => typeof value === 'string')
          .join('; ') ||
        failure.details?.message ||
        failure.message
  } finally {
    if (current === requirementsSequence) requirementsLoading.value = false
  }
}
watch([selectedIds, recipientIds], loadRequirements, { deep: true })
onBeforeUnmount(() => {
  ++requirementsSequence
})

async function submit() {
  if (
    submitting.value ||
    submittedRequest.value ||
    props.loading ||
    props.error ||
    requirementsLoading.value ||
    requirementsError.value ||
    Boolean(disabledReason.value)
  )
    return
  message.value = ''
  validationMessages.value = []
  if (!selected.value.length) {
    message.value = 'Please select at least one letter type.'
    return
  }
  const requestData = Object.fromEntries(
    fields.value
      .filter((field) => values[field.key] != null && String(values[field.key]).trim() !== '')
      .map((field) => [field.key, values[field.key]]),
  )
  submitting.value = true
  try {
    submittedRequest.value = await submitEmployeeLetterRequest({
      template_ids: selected.value.map((type) => type.id),
      request_data: requestData,
      recipient_ids: Object.fromEntries(
        Object.entries(recipientIds).filter(
          ([id, value]) => selectedIds.value.includes(id) && value,
        ),
      ),
    })
  } catch (failure) {
    if (failure.status === 422) {
      message.value = 'Please check the selected letter types and additional information.'
      validationMessages.value = Object.values(failure.errors || {})
        .flat()
        .filter((value) => typeof value === 'string' && value.trim())
    } else if ([401, 403].includes(failure.status)) {
      message.value = failure.message
    } else {
      message.value = 'Unable to submit the letter request.'
    }
  } finally {
    submitting.value = false
  }
}
</script>
<template>
  <form class="employee-form" :aria-busy="submitting" @submit.prevent="submit">
    <section
      class="admin-surface"
      :aria-busy="loading"
      :inert="submitting || Boolean(submittedRequest)"
    >
      <header>
        <h2>Choose Letter Types</h2>
        <p>
          Only templates assigned by your administrator appear here. Your saved employee details
          fill the letter automatically.
        </p>
      </header>
      <div class="form-body">
        <p v-if="loading" class="muted" role="status">Loading available letter types…</p>
        <div v-else-if="error" role="alert">
          <h3>Unable to load available letter types.</h3>
          <p class="muted">{{ error }}</p>
          <button class="admin-primary-button" type="button" @click="$emit('retry')">Retry</button>
        </div>
        <div v-else-if="letterTypes.length" class="type-grid">
          <label v-for="type in letterTypes" :key="type.id" class="type-choice"
            ><input v-model="selectedIds" type="checkbox" :value="type.id" /><span
              ><strong>{{ type.label }}</strong
              ><small
                >{{ type.letterType
                }}<template v-if="type.language"> · {{ type.language }}</template
                ><template v-if="type.version != null">
                  · Version {{ type.version }}</template
                ></small
              ></span
            ></label
          >
        </div>
        <div v-else>
          <h3>No letter templates have been assigned yet.</h3>
          <p class="muted">
            Contact your administrator to assign the letters relevant to your account.
          </p>
        </div>
      </div>
    </section>
    <section
      v-if="selectedIds.length"
      class="admin-surface"
      :inert="submitting || Boolean(submittedRequest)"
      aria-labelledby="letter-information-title"
    >
      <header>
        <h2 id="letter-information-title">Letter details</h2>
        <p>
          Review the brief letter details and complete any required fields.
        </p>
      </header>
      <div class="form-body">
        <p v-if="requirementsLoading" class="muted" role="status">
          Checking required information...
        </p>
        <p v-else-if="requirementsError" class="validation-error" role="alert">
          {{ requirementsError }}
          <button type="button" class="admin-text-link" @click="loadRequirements">
            Retry loading letter details
          </button>
        </p>
        <div v-else-if="configurationBlocked" class="letter-configuration-notice" role="alert">
          <h3>
            {{
              administratorConfigurationBlocked
                ? 'This letter is temporarily unavailable.'
                : 'Your approved employee profile needs an administrator update.'
            }}
          </h3>
          <p>
            {{ administratorConfigurationBlocked
              ? 'Contact your administrator for help with this letter.'
              : 'Ask your administrator to complete the missing details in your approved employee profile.' }}
            Your entries here are kept while you retry.
          </p>
          <ul v-if="profileIssues.length">
            <li v-for="(gap, index) in profileIssues" :key="index">{{ gap.description }}</li>
          </ul>
        </div>
        <div v-if="requirements && !requirementsLoading && !requirementsError" class="letter-details-grid">
          <section v-for="template in detailGroups" :key="template.template_id" class="letter-detail-column">
            <h3>{{ template.template_name }}</h3>
            <dl v-if="template.briefDetails.length" class="brief-letter-details">
              <div v-for="field in template.briefDetails" :key="field.key">
                <dt>{{ field.label }}</dt><dd>{{ field.value }}</dd>
              </div>
            </dl>
            <label v-if="template.recipient?.mode === 'select'" class="recipient-choice">
              <span>Which organization or branch will receive this letter?</span>
              <select v-model="recipientIds[template.template_id]" :disabled="requirementsLoading" :required="!template.recipient.selected_id">
                <option :value="undefined">{{ template.recipient.default_id ? 'Use the approved default recipient' : 'Select an approved recipient' }}</option>
                <option v-for="recipient in template.recipient.options" :key="recipient.id" :value="recipient.id">{{ recipient.name }}</option>
              </select>
            </label>
            <div v-if="template.fields.length" class="field-grid template-field-grid">
          <label v-for="field in template.fields" :key="field.key"
            ><span>{{ field.label }}{{ field.required ? ' (required)' : '' }}</span
            ><textarea
              v-if="field.type === 'textarea'"
              v-model="values[field.key]"
              :required="field.required"
            ></textarea
            ><select
              v-else-if="field.type === 'select'"
              v-model="values[field.key]"
              :required="field.required"
            >
              <option value="">Select an option</option>
              <option
                v-for="option in field.options ?? []"
                :key="option.value"
                :value="option.value"
              >
                {{ option.label }}
              </option></select
            ><input
              v-else
              v-model="values[field.key]"
              :type="['text', 'date', 'number', 'email'].includes(field.type) ? field.type : 'text'"
              :required="field.required"
            /><small class="request-field-help">{{ field.description }}</small></label
          >
            </div>
            <p v-else-if="!configurationBlocked" class="muted">No additional information is needed for this letter.</p>
          </section>
        </div>
      </div>
    </section>
    <section class="admin-surface">
      <header><h2>Submission Summary</h2></header>
      <div class="form-body">
        <dl class="summary-overview">
          <dt>Selected letters</dt>
          <dd>{{ selected.map((type) => type.label).join(', ') || 'No letter selected' }}</dd>
          <dt>Employee account</dt>
          <dd>{{ auth.user?.employee?.full_name || auth.user?.employee?.emp_no || 'Employee' }}</dd>
        </dl>
        <p v-if="requirementsLoading" class="muted" role="status">
          Loading the current letter summary...
        </p>
        <p v-else-if="requirementsError" class="muted">
          The latest letter details are unavailable. Reload them to review the summary.
        </p>
        <section v-if="fields.some(field => values[field.key] != null && String(values[field.key]).trim())" class="request-summary-section">
          <h3>Your request details</h3>
          <dl>
            <template v-for="field in fields.filter(field => values[field.key] != null && String(values[field.key]).trim())" :key="field.key">
              <dt>{{ field.label }}</dt><dd>{{ values[field.key] }}</dd>
            </template>
          </dl>
        </section>
        <template v-if="submittedRequest">
          <div role="status">
            <h3>Letter request submitted successfully.</h3>
            <p>
              Tracking ID:
              <strong class="admin-tracking-id">{{ submittedRequest.tracking_id }}</strong>
            </p>
          </div>
          <p><RouterLink to="/employee/requests">View My Requests</RouterLink></p>
          <p><RouterLink to="/employee/dashboard">Back to Dashboard</RouterLink></p>
        </template>
        <template v-else>
          <button
            class="admin-primary-button"
            type="submit"
            :disabled="submitting || loading || Boolean(error) || Boolean(disabledReason)"
            aria-describedby="request-submit-help"
          >
            {{ submitting ? 'Submitting...' : 'Submit Request' }}
          </button>
          <p v-if="disabledReason" id="request-submit-help" class="validation-error">
            {{ disabledReason }}
          </p>
          <p v-if="submitting" role="status" class="muted">Submitting your letter request…</p>
          <div v-if="message" role="alert">
            <p class="muted">{{ message }}</p>
            <ul v-if="validationMessages.length">
              <li v-for="(validationMessage, index) in validationMessages" :key="index">
                {{ validationMessage }}
              </li>
            </ul>
          </div>
        </template>
      </div>
    </section>
  </form>
</template>
<style scoped>
.employee-form {
  display: grid;
  gap: 24px;
}
header {
  padding: 20px 24px;
  background: #dceaf3;
  border-bottom: 1px solid #b7ccd9;
}
header h2 {
  margin: 0;
  font-size: 22px;
}
header p,
.muted {
  font-size: 13px;
  line-height: 1.5;
  color: var(--text-secondary);
}
.form-body {
  padding: 24px;
}
.type-grid,
.field-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px;
}
.type-choice {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 16px;
  border: 1px solid #bfd0dc;
  border-radius: 12px;
  cursor: pointer;
}
.type-choice:has(input:checked) {
  background: #e8f1f7;
  border-color: #1769aa;
}
.type-choice strong,
.type-choice small {
  display: block;
}
.type-choice small {
  margin-top: 4px;
  font-size: 12px;
  line-height: 1.4;
  color: var(--text-secondary);
}
.field-grid label > span {
  display: block;
  margin-bottom: 8px;
  font-size: 13px;
  font-weight: 700;
  color: var(--text-primary);
}
.field-grid input,
.field-grid select,
.field-grid textarea {
  width: 100%;
  min-height: 48px;
  padding: 12px;
  font: inherit;
  color: var(--text-primary);
  border: 1px solid #bfd0dc;
  border-radius: 12px;
  background: white;
}
dt {
  font-weight: 700;
  font-size: 13px;
  margin-top: 18px;
}
dt:first-child {
  margin-top: 0;
}
dd {
  margin: 7px 0 0;
  font-size: 14px;
  overflow-wrap: anywhere;
}
@media (max-width: 640px) {
  .type-grid,
  .field-grid {
    grid-template-columns: minmax(0, 1fr);
  }
  header,
  .form-body {
    padding: 20px;
  }
}
.letter-configuration-notice {
  padding: 16px;
  border: 1px solid #e5c7a5;
  border-radius: 10px;
  background: #fff9ef;
  color: #6b4b27;
  font-size: 14px;
  line-height: 1.6;
  margin-bottom: 20px;
}
.letter-configuration-notice h3 {
  margin: 0 0 8px;
  font-size: 17px;
}
.letter-recipient-panel {
  margin: 20px 0;
  padding: 18px;
  border: 1px solid var(--border);
  border-radius: 10px;
}
.letter-recipient-panel h3 {
  font-size: 17px;
  margin-top: 0;
}
.letter-recipient-panel label {
  display: grid;
  gap: 8px;
  color: var(--text-primary);
}
.approved-recipient-preview {
  margin-top: 16px;
  padding: 16px;
  background: #f2f8fc;
  border-radius: 8px;
  font-size: 14px;
  line-height: 1.6;
}
.approved-recipient-preview p {
  margin: 8px 0;
}
.request-field-help {
  display: block;
  margin-top: 6px;
  color: var(--text-secondary);
  font-size: 12px;
  line-height: 1.5;
}
.employee-form .type-choice {
  color: var(--text-primary);
}
.employee-form .type-choice strong {
  color: var(--text-primary);
  font-size: 15px;
  line-height: 1.5;
}
.employee-form .type-choice small {
  color: var(--text-secondary);
}
.employee-form .type-choice:has(input:checked) {
  background: #edf6fc;
  color: var(--text-primary);
}
.request-summary-section {
  margin-top: 20px;
  padding: 18px;
  border: 1px solid var(--border);
  border-radius: 10px;
  background: #f8fafc;
}
.request-summary-section h3 {
  margin: 0 0 10px;
  color: var(--text-primary);
  font-size: 17px;
}
.request-summary-section dt {
  color: var(--text-secondary);
  font-weight: 600;
  font-size: 14px;
}
.request-summary-section dd {
  color: var(--text-primary);
  font-size: 15px;
  line-height: 1.6;
}
.letter-details-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 20px; align-items: start; }
.letter-detail-column { min-width: 0; padding: 20px; border: 1px solid var(--border); border-radius: 10px; background: #f2f5f8; }
.letter-detail-column:only-child { grid-column: 1 / -1; }
.letter-detail-column h3 { margin: 0 0 18px; font-size: 17px; color: var(--text-primary); }
.template-field-grid { grid-template-columns: minmax(0, 1fr); }
.brief-letter-details { margin: 0 0 16px; display: grid; gap: 8px; }
.brief-letter-details > div { display: grid; grid-template-columns: minmax(120px, .8fr) minmax(0, 1.2fr); gap: 12px; padding-bottom: 8px; border-bottom: 1px solid var(--border-soft); }
.brief-letter-details dt { margin: 0; font-size: 13px; font-weight: 500; color: var(--text-secondary); }
.brief-letter-details dd { margin: 0; font-size: 13px; line-height: 1.5; color: var(--text-primary); }
.recipient-choice { display: grid; gap: 8px; margin-bottom: 18px; font-size: 14px; font-weight: 600; color: var(--text-primary); }
@media (max-width: 900px) { .letter-details-grid { grid-template-columns: minmax(0, 1fr); } }
</style>
