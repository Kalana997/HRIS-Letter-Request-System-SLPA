<script setup>
import { computed, nextTick, reactive, ref, watch, onBeforeUnmount } from 'vue'
import AuthLayout from '@/components/AuthLayout.vue'
import { useSinhalaAutofill } from '@/composables/useSinhalaAutofill'
import { apiRequest } from '@/services/api'
import {
  registrationSections,
  registerEmployee,
  validateRegistration,
  localToday,
  normalizeRegistration,
  normalizeRegistrationField,
  normalizeEnglishWords,
  registrationFieldErrors,
  duplicateEmailMessage,
} from '@/services/employeeRegistration'

const form = reactive(
  Object.fromEntries(
    registrationSections.flatMap((section) => section.fields).map((field) => [field.key, '']),
  ),
)
const props = defineProps({ applicationMode: { type: Boolean, default: false } })
const lookup = reactive({ email: '', password: '' })
const applicationLoaded = ref(false)
const applicationStatus = ref('')
const emailVerified = ref(false)
const verificationMessage = ref('')
const resendAt = ref(0)
const resendSeconds = ref(0)
let resendTimer
onBeforeUnmount(() => {
  clearInterval(resendTimer)
  lookup.password = ''
  form.password = ''
  form.password_confirmation = ''
})
const rejectionReason = ref('')
const photo = ref(null)
const { edited, suggestions, markEdited, useSuggestion } = useSinhalaAutofill(form)
const photoInput = ref(null)
const errors = ref({})
const registrationForm = ref(null)
const touched = reactive({})
const composing = new Set()
const visiblePasswords = reactive({})
const fields = registrationSections.flatMap((section) => section.fields)
const normalizedFields = ['full_name', 'designation', 'executive_grade', 'emp_no']
const duplicateEmail = computed(() => errors.value.email === duplicateEmailMessage)
function validateField(key) {
  const current = validateRegistration(form, photo.value)
  if (current[key]) errors.value[key] = current[key]
  else delete errors.value[key]
}
function fieldInput(key, event) {
  if (event.isComposing || event.target.composing || composing.has(key)) return
  form[key] = event.target.value
  if (['service_no', 'emp_no', 'executive_grade', 'full_name', 'designation'].includes(key)) {
    const start = event.target.selectionStart
    const end = event.target.selectionEnd
    form[key] = ['full_name', 'designation'].includes(key)
      ? normalizeEnglishWords(form[key], {
          preserveAbbreviations: key === 'designation',
          typing: true,
        })
      : form[key].replace(/[a-z]/g, (letter) => letter.toUpperCase())
    event.target.value = form[key]
    if (start != null) event.target.setSelectionRange(start, end)
  }
  markEdited(key)
  if (normalizedFields.includes(key)) touched[key] = true
  if (touched[key]) validateField(key)
}
function fieldBlur(key, event) {
  if (composing.has(key)) return
  form[key] = normalizeRegistrationField(key, event.target.value)
  event.target.value = form[key]
  markEdited(key)
  touched[key] = true
  validateField(key)
}
function compositionEnded(key, event) {
  composing.delete(key)
  fieldInput(key, event)
}
function fieldChanged(key, event) {
  fieldInput(key, event)
  touched[key] = true
  validateField(key)
}
function photoChanged(event) {
  photo.value = event.target.files?.[0] || null
  validateField('profile_photo')
}
for (const field of fields) {
  watch(
    () => form[field.key],
    () => {
      if (touched[field.key] && !composing.has(field.key)) validateField(field.key)
      if (field.key === 'password' && touched.password_confirmation)
        validateField('password_confirmation')
      if (field.key === 'appointment_date' && touched.retirement_date)
        validateField('retirement_date')
      if (field.key === 'employee_category' && form.employee_category !== 'executive') {
        form.executive_grade = ''
        delete errors.value.executive_grade
      }
    },
  )
}
function synchronizeAutofill() {
  const changes = fields.flatMap(({ key }) => {
    const input = registrationForm.value?.elements.namedItem(key)
    return input && input.value !== form[key] ? [[key, input.value]] : []
  })
  for (const [key, value] of changes) {
    form[key] = value
    markEdited(key)
  }
  Object.assign(form, normalizeRegistration(form))
}
const error = ref('')
const errorSummary = ref(null)
const loading = ref(false)
const success = ref(false)
const today = localToday()
const suggestedTemplateName = computed(() => {
  if (!form.employee_category || !form.requested_letter_variant || !form.preferred_letter_language)
    return ''
  const prefix =
    form.preferred_letter_language === 'Sinhala'
      ? 'Sinhala'
      : form.employee_category === 'executive'
        ? 'Executive'
        : 'English'
  const variant = { Age55: 'age 55', Age60: 'age 60', Probation: 'probation' }[
    form.requested_letter_variant
  ]
  return form.preferred_letter_language === 'Both'
    ? `${form.employee_category === 'executive' ? 'Executive' : 'English'} ${variant} and Sinhala ${variant}`
    : `${prefix} ${variant}`
})

async function checkApplication() {
  if (loading.value) return
  loading.value = true
  error.value = ''
  applicationStatus.value = ''
  try {
    const result = await apiRequest('/employee/application', {
      method: 'POST',
      body: { ...lookup },
    })
    applicationStatus.value = result.data.approval_status
    emailVerified.value = result.data.email_verified
    rejectionReason.value = result.data.rejection_reason || ''
    if (result.data.application) {
      const account = result.data.application
      for (const key of Object.keys(form))
        form[key] = String(account.employee?.[key] ?? account[key] ?? '')
      form.application_email = lookup.email
      form.password = lookup.password
      form.password_confirmation = lookup.password
      for (const key of ['full_name_si', 'designation_si', 'sinhala_honorific']) markEdited(key)
      applicationLoaded.value = true
    }
  } catch (failure) {
    error.value =
      Object.values(failure.errors || {})
        .flat()
        .join(' ') || failure.message
  } finally {
    lookup.password = ''
    loading.value = false
  }
}
async function resendVerification() {
  if (loading.value || resendSeconds.value > 0 || !lookup.password) return
  loading.value = true
  error.value = ''
  try {
    const result = await apiRequest('/email/verification/resend', {
      method: 'POST',
      body: { ...lookup },
    })
    verificationMessage.value = result.message
    resendAt.value = Date.now() + 60000
    resendSeconds.value = 60
    clearInterval(resendTimer)
    resendTimer = setInterval(() => {
      resendSeconds.value = Math.max(0, Math.ceil((resendAt.value - Date.now()) / 1000))
      if (!resendSeconds.value) clearInterval(resendTimer)
    }, 1000)
  } catch (failure) {
    error.value = failure.message
  } finally {
    lookup.password = ''
    loading.value = false
  }
}

async function submit() {
  if (loading.value || success.value) return
  error.value = ''
  synchronizeAutofill()
  for (const field of fields) touched[field.key] = true
  errors.value = validateRegistration(form, photo.value)
  if (Object.keys(errors.value).length) {
    error.value = 'Please correct the fields below.'
    await nextTick()
    errorSummary.value?.focus()
    return
  }
  loading.value = true
  try {
    const result = await registerEmployee(form, photo.value, props.applicationMode)
    emailVerified.value = result.email_verified === true
    verificationMessage.value =
      result.email_sent === false
        ? 'Your application was saved, but the verification email could not be sent. Use Application status to resend it.'
        : 'Check your inbox and spam folder for your verification link.'
    success.value = true
    for (const key of Object.keys(form)) form[key] = ''
    photo.value = null
    if (photoInput.value) photoInput.value.value = ''
    window.scrollTo({ top: 0, behavior: 'instant' })
  } catch (failure) {
    errors.value = registrationFieldErrors(failure.errors)
    error.value = failure.message || 'Unable to submit your account. Please try again.'
    await nextTick()
    errorSummary.value?.focus()
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <AuthLayout class="registration-page">
    <nav class="registration-navigation" aria-label="Breadcrumb">
      <RouterLink :to="{ name: 'employee-login' }">Employee sign in</RouterLink>
      <span aria-hidden="true">/</span>
      <span aria-current="page">{{
        applicationMode ? 'Application status' : 'Create account'
      }}</span>
    </nav>
    <section class="registration-card" aria-labelledby="registration-title">
      <header>
        <div class="registration-brand">
          <img
            src="@/assets/images/slpa-official-transparent.png"
            alt="Sri Lanka Ports Authority"
            width="44"
            height="44"
          />
          <div><strong>Sri Lanka Ports Authority</strong><span>Employee service letters</span></div>
        </div>
        <span class="registration-eyebrow">SLPA · EMPLOYEE ACCESS</span>
        <h1 id="registration-title">
          {{ applicationMode ? 'Check or correct your application' : 'Create employee account' }}
        </h1>
        <p>Your details will be reviewed by an administrator before you can sign in.</p>
        <details class="autofill-info">
          <summary>About Sinhala suggestions</summary>
          <p>
            English entries suggest Sinhala automatically. Known job titles use translations; other
            titles use approximate phonetic spelling. Check official names and titles before
            submitting. Your corrections are kept.
          </p>
        </details>
      </header>
      <div v-if="success" class="registration-success" role="status">
        <h2>Account submitted</h2>
        <p>
          {{
            emailVerified
              ? 'Your account is awaiting administrator approval.'
              : 'Your application is awaiting Administrator approval. Email verification is optional for recovery and notifications.'
          }}
        </p>
        <p>{{ verificationMessage }}</p>
        <RouterLink :to="{ name: 'employee-application' }"
          >Check application status / resend verification</RouterLink
        >
        <p>
          Once approved, sign in to see only the letter templates confirmed by your administrator.
        </p>
      </div>
      <form
        v-else-if="applicationMode && !applicationLoaded"
        class="application-lookup"
        :aria-busy="loading"
        @submit.prevent="checkApplication"
      >
        <p>
          Use the email address and password you chose when registering. This checks your
          application without opening an employee session.
        </p>
        <p v-if="error" class="registration-error-summary" role="alert">{{ error }}</p>
        <div v-if="applicationStatus" class="application-state" role="status">
          <strong>{{ applicationStatus }}</strong>
          <p>
            {{
              !emailVerified
                ? 'Email is not verified. Verification is optional for recovery and notifications; it does not block approval or sign-in.'
                : applicationStatus === 'pending'
                  ? 'Your account is waiting for administrator approval.'
                  : applicationStatus === 'approved'
                    ? 'Your account is approved. You can sign in.'
                    : 'Please contact the administrator about this account.'
            }}
          </p>
        </div>
        <p v-if="verificationMessage" role="status">{{ verificationMessage }}</p>
        <label for="application-email">Email address</label
        ><input
          id="application-email"
          v-model="lookup.email"
          type="email"
          autocomplete="email"
          required
          :disabled="loading"
        />
        <label for="application-password">SLPA Login Password</label
        ><input
          id="application-password"
          v-model="lookup.password"
          type="password"
          autocomplete="current-password"
          required
          :disabled="loading"
        />
        <button class="login-button" type="submit" :disabled="loading">
          {{ loading ? 'Checking…' : 'Check application status' }}
        </button>
        <button
          v-if="applicationStatus && !emailVerified"
          class="login-button"
          type="button"
          :disabled="loading || !lookup.password || resendSeconds > 0"
          @click="resendVerification"
        >
          {{ resendSeconds > 0 ? `Resend in ${resendSeconds}s` : 'Resend verification email' }}
        </button>
      </form>
      <form v-else ref="registrationForm" novalidate :aria-busy="loading" @submit.prevent="submit">
        <div
          v-if="applicationMode && rejectionReason"
          class="registration-error-summary"
          role="status"
        >
          <strong>Your application was rejected.</strong>
          <p>{{ rejectionReason }}</p>
          <p>
            Correct the details below and resubmit. Use your current password to confirm the
            correction. Changing the email resets its optional verification status.
          </p>
        </div>
        <p
          v-if="error"
          ref="errorSummary"
          class="registration-error-summary"
          tabindex="-1"
          role="alert"
        >
          {{ error }}
        </p>
        <fieldset
          v-for="(section, sectionIndex) in registrationSections"
          :key="section.title"
          :disabled="loading"
        >
          <legend>
            <span class="section-number">{{ sectionIndex + 1 }}</span
            >{{ section.title }}
          </legend>
          <p
            v-if="section.title === 'Letter preference' && suggestedTemplateName"
            class="letter-preference-preview"
            role="status"
          >
            Suggested template: <strong>{{ suggestedTemplateName }}</strong
            >. Your administrator will confirm access before you sign in.
          </p>
          <div class="registration-grid">
            <template v-for="field in section.fields" :key="field.key">
              <div
                v-if="!field.executiveOnly || form.employee_category === 'executive'"
                class="registration-field"
              >
                <label :for="field.key"
                  >{{ field.label }}<span v-if="!field.optional" aria-hidden="true"> *</span></label
                >
                <select
                  v-if="field.options"
                  :id="field.key"
                  v-model="form[field.key]"
                  @change="fieldChanged(field.key, $event)"
                  @blur="fieldBlur(field.key, $event)"
                  :name="field.key"
                  :lang="field.lang"
                  required
                  :aria-invalid="Boolean(errors[field.key])"
                  :aria-describedby="
                    [
                      field.help ? `${field.key}-help` : '',
                      errors[field.key] ? `${field.key}-error` : '',
                    ]
                      .filter(Boolean)
                      .join(' ') || undefined
                  "
                >
                  <option disabled value="">Select an option</option>
                  <option v-for="[value, label] in field.options" :key="value" :value="value">
                    {{ label }}
                  </option>
                </select>
                <div
                  v-else
                  class="registration-input"
                  :class="{ 'has-password-toggle': field.type === 'password' }"
                >
                  <input
                    :id="field.key"
                    v-model="form[field.key]"
                    @input="fieldInput(field.key, $event)"
                    @blur="fieldBlur(field.key, $event)"
                    @compositionstart="composing.add(field.key)"
                    @compositionend="compositionEnded(field.key, $event)"
                    :name="field.key"
                    :type="
                      field.type === 'password' && visiblePasswords[field.key]
                        ? 'text'
                        : field.type || 'text'
                    "
                    :readonly="
                      applicationMode &&
                      ['username', 'password', 'password_confirmation'].includes(field.key)
                    "
                    :lang="field.lang"
                    :autocomplete="field.autocomplete || 'off'"
                    :placeholder="field.placeholder"
                    :maxlength="field.key === 'service_no' ? undefined : field.max"
                    :autocapitalize="
                      ['email', 'emp_no', 'service_no'].includes(field.key) ? 'none' : undefined
                    "
                    :spellcheck="
                      ['email', 'emp_no', 'service_no'].includes(field.key) ? false : undefined
                    "
                    :minlength="field.type === 'password' ? 12 : undefined"
                    :max="field.key === 'appointment_date' ? today : undefined"
                    :required="!field.optional"
                    :aria-invalid="Boolean(errors[field.key])"
                    :aria-describedby="
                      [
                        field.help ? `${field.key}-help` : '',
                        errors[field.key] ? `${field.key}-error` : '',
                      ]
                        .filter(Boolean)
                        .join(' ') || undefined
                    "
                  />
                  <button
                    v-if="field.type === 'password'"
                    class="registration-password-toggle"
                    type="button"
                    :aria-label="`${visiblePasswords[field.key] ? 'Hide' : 'Show'} ${field.label}`"
                    :aria-pressed="Boolean(visiblePasswords[field.key])"
                    :aria-controls="field.key"
                    @click="visiblePasswords[field.key] = !visiblePasswords[field.key]"
                  >
                    <svg
                      viewBox="0 0 24 24"
                      fill="none"
                      stroke="currentColor"
                      stroke-width="1.6"
                      aria-hidden="true"
                    >
                      <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z" />
                      <circle cx="12" cy="12" r="3" />
                      <path v-if="visiblePasswords[field.key]" d="m3 3 18 18" />
                    </svg>
                  </button>
                </div>
                <small v-if="field.help" :id="`${field.key}-help`">{{ field.help }}</small>
                <template v-if="edited[field.key]">
                  <button
                    v-if="suggestions[field.key] && suggestions[field.key] !== form[field.key]"
                    class="suggestion-button"
                    type="button"
                    @click="useSuggestion(field.key)"
                  >
                    Use suggestion
                  </button>
                </template>
                <p
                  v-if="errors[field.key]"
                  :id="`${field.key}-error`"
                  class="field-error"
                  aria-live="polite"
                >
                  {{ errors[field.key] }}
                </p>
                <RouterLink
                  v-if="field.key === 'email' && duplicateEmail"
                  class="duplicate-application-link"
                  :to="{ name: 'employee-application' }"
                  >Check application status</RouterLink
                >
              </div>
            </template>
          </div>
        </fieldset>
        <fieldset :disabled="loading">
          <legend><span class="section-number">4</span>Profile photo</legend>
          <div class="registration-field">
            <label for="profile_photo">Employee photo (optional)</label>
            <input
              id="profile_photo"
              ref="photoInput"
              name="profile_photo"
              type="file"
              accept="image/jpeg,image/png,image/webp"
              :aria-invalid="Boolean(errors.profile_photo)"
              :aria-describedby="
                errors.profile_photo ? 'photo-help profile_photo-error' : 'photo-help'
              "
              @change="photoChanged"
            />
            <small id="photo-help">JPG, PNG or WebP · Up to 2 MB.</small>
            <p v-if="errors.profile_photo" id="profile_photo-error" class="field-error">
              {{ errors.profile_photo }}
            </p>
          </div>
        </fieldset>
        <p class="registration-note">* Required fields. Check your details before submitting.</p>
        <button class="login-button" type="submit" :disabled="loading">
          {{
            loading
              ? 'Submitting account…'
              : applicationMode
                ? 'Resubmit corrected application'
                : 'Submit account for approval'
          }}
        </button>
      </form>
      <RouterLink class="access-back" :to="{ name: 'employee-login' }"
        >Back to employee sign in</RouterLink
      >
    </section>
  </AuthLayout>
</template>

<style scoped>
.registration-input {
  position: relative;
  min-width: 0;
}
.has-password-toggle input {
  padding-right: 52px;
}
.registration-password-toggle {
  position: absolute;
  top: 1px;
  right: 1px;
  display: grid;
  place-items: center;
  width: 44px;
  height: 44px;
  padding: 10px;
  border: 0;
  border-radius: 7px;
  background: transparent;
  color: #c5e6ff;
  cursor: pointer;
}
.registration-password-toggle svg {
  width: 22px;
  height: 22px;
}
.registration-password-toggle:hover:not(:disabled) {
  background: #c5e6ff14;
  color: #fff;
}
.registration-password-toggle:focus-visible,
.duplicate-application-link:focus-visible {
  outline: 3px solid #f1d58d;
  outline-offset: 2px;
}
.duplicate-application-link {
  color: #9ae4ff;
  font-size: 13px;
  text-underline-offset: 3px;
}
.application-lookup {
  display: grid;
  gap: 14px;
  margin-top: 24px;
}
.application-lookup p {
  font-size: 14px;
  line-height: 1.6;
}
.application-state {
  padding: 14px;
  border: 1px solid #9ae4ff55;
  border-radius: 8px;
}
.application-state strong {
  text-transform: capitalize;
}
.autofill-info {
  padding: 12px 14px;
  border-left: 2px solid #9ae4ff80;
  border-radius: 4px;
  background: #9ae4ff0d;
}
.autofill-info summary {
  color: #9ae4ff;
  font-size: 12px;
  cursor: pointer;
}
.autofill-info p {
  font-size: 12px;
  margin-bottom: 0;
}
.suggestion-button {
  align-self: flex-start;
  padding: 6px 0;
  border: 0;
  background: transparent;
  color: #9ae4ff;
  font: inherit;
  font-size: 12px;
  text-align: left;
  text-decoration: underline;
  text-underline-offset: 3px;
}
.suggestion-button:hover {
  color: #fff;
}
.registration-page.login-page {
  display: block;
  height: auto;
  min-height: 100dvh;
  overflow: visible;
  padding: 28px 24px 48px;
}
.registration-page :deep(.auth-background) {
  position: fixed;
  height: 100dvh;
  background-image:
    linear-gradient(#0626481a, #06264833), url('../assets/images/slpa-unified-background.png');
  background-size: cover;
  background-position: center;
}
.registration-navigation {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 12px;
  max-width: 740px;
  margin: 0 auto 18px;
  padding: 12px 16px;
  border: 1px solid #ffffff35;
  border-radius: 10px;
  background: #08294dbf;
  backdrop-filter: blur(8px);
  -webkit-backdrop-filter: blur(8px);
  color: #ffffffc4;
  font-size: 13px;
}
.registration-navigation a {
  color: #fff;
  text-underline-offset: 4px;
}
.registration-navigation [aria-current='page'] {
  color: #f6d67e;
  font-weight: 600;
}
.registration-card {
  max-width: 740px;
  margin: 0 auto;
  padding: clamp(22px, 3vw, 32px);
  background: linear-gradient(145deg, #0c3760b8, #051935cc);
  border: 1px solid #d0eaff59;
  border-top-color: #e2f3ff80;
  border-radius: 20px;
  backdrop-filter: blur(10px) saturate(110%);
  -webkit-backdrop-filter: blur(10px) saturate(110%);
  box-shadow: 0 16px 48px #00152d40;
  color: #f5f8ff;
}
.registration-brand {
  display: flex;
  align-items: center;
  gap: 12px;
  padding-bottom: 18px;
  margin-bottom: 18px;
  border-bottom: 1px solid #ffffff24;
}
.registration-brand img {
  object-fit: contain;
}
.registration-brand strong {
  display: block;
  font-size: 14px;
  font-weight: 650;
}
.registration-brand span {
  display: block;
  margin-top: 4px;
  color: #b9cde2;
  font-size: 12px;
}
.registration-eyebrow {
  color: #9ae4ff;
  font-size: 12px;
  font-weight: 700;
  letter-spacing: 0.12em;
}
h1 {
  font-size: clamp(22px, 2.5vw, 26px);
  font-weight: 650;
  line-height: 1.3;
  letter-spacing: -0.025em;
  margin: 10px 0;
}
header p,
.registration-note {
  color: #d2e0ef;
  line-height: 1.6;
  font-size: 14px;
}
fieldset {
  min-width: 0;
  margin: 26px 0 0;
  padding: 16px 0 0;
  border: 0;
}
legend {
  padding: 0 12px 0 0;
  font-size: 15px;
  font-weight: 650;
  line-height: 1.4;
}
.section-number {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 26px;
  height: 26px;
  margin-right: 10px;
  border-radius: 8px;
  background: #9ae4ff18;
  color: #9ae4ff;
  font-size: 12px;
  font-weight: 700;
}
.registration-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px 22px;
}
.registration-field {
  display: flex;
  min-width: 0;
  flex-direction: column;
  gap: 8px;
}
label {
  font-size: 13px;
  line-height: 1.5;
  font-weight: 600;
  color: #e5eef8;
  margin-bottom: 0;
}
input,
select {
  width: 100%;
  min-width: 0;
  min-height: 46px;
  box-sizing: border-box;
  padding: 11px 12px;
  border: 1px solid #ffffff33;
  border-radius: 8px;
  color: #f5f8ff;
  background: #09243ee6;
  color-scheme: dark;
  font: inherit;
  font-size: 14px;
  line-height: 1.5;
  transition:
    border-color 150ms ease,
    background-color 150ms ease;
}
input:hover,
select:hover {
  border-color: #c5e6ff73;
}
select option {
  color: #f5f8ff;
  background: #0b2340;
}
header,
legend,
label {
  text-shadow: 0 1px 3px #00152d66;
}
input[type='file'] {
  padding: 12px;
  border-style: dashed;
  background: #ffffff05;
}
input[type='file']::file-selector-button {
  margin-right: 12px;
  padding: 7px 12px;
  border: 1px solid #ffffff33;
  border-radius: 6px;
  background: #173e63;
  color: #e5eef8;
  cursor: pointer;
  font: inherit;
  font-size: 13px;
}
input:focus-visible,
select:focus-visible {
  outline: 3px solid #9ae4ff33;
  outline-offset: 2px;
  border-color: #9ae4ff;
  background: #09243ef5;
}
input[aria-invalid='true'],
select[aria-invalid='true'] {
  border-color: #f3a3ad;
}
small {
  color: #d2e0ef;
  font-size: 12px;
  line-height: 1.5;
}
.field-error {
  margin: 0;
  color: #ffb8c0;
  font-size: 13px;
  line-height: 1.5;
  overflow-wrap: anywhere;
}
.registration-error-summary {
  background: #fff1f2;
  border: 1px solid #e1a0a7;
  border-radius: 8px;
  padding: 14px;
  color: #8e1825;
}
.registration-note {
  margin: 24px 0;
  font-size: 13px;
}
.registration-success {
  font-size: 14px;
  margin: 28px 0;
  padding: 20px;
  border: 1px solid #9acfb6;
  border-radius: 12px;
  color: #145335;
  background: #eefaf3;
  line-height: 1.6;
}
.login-button {
  margin: 0;
  background: linear-gradient(110deg, #087fbd, #145bd4);
  border: 1px solid #65b1ff77;
  box-shadow: none;
  font-size: 14px;
  border-radius: 8px;
}
.login-button:hover:not(:disabled) {
  background: linear-gradient(110deg, #0a8acb, #1965e3);
  box-shadow: none;
  transform: none;
}
.access-back {
  display: inline-block;
  color: #9ae4ff;
  margin-top: 24px;
  text-underline-offset: 4px;
}
#designation,
#designation_si {
  min-height: 42px;
  padding: 9px 11px;
  font-size: 13px;
}
@media (max-width: 600px) {
  #designation,
  #designation_si {
    font-size: 16px;
  }
  input,
  select {
    font-size: 16px;
  }
  .registration-grid {
    grid-template-columns: 1fr;
  }
  .registration-page.login-page {
    padding: 20px 12px;
  }
  .registration-card {
    background: linear-gradient(145deg, #0c3760d9, #051935e6);
  }
}
@supports not ((backdrop-filter: blur(10px)) or (-webkit-backdrop-filter: blur(10px))) {
  .registration-card {
    background: #0b2c4ff5;
  }
}
@media (prefers-reduced-motion: reduce) {
  input,
  select {
    transition: none;
  }
}
.letter-preference-preview {
  padding: 12px 14px;
  margin: 0 0 18px;
  border: 1px solid #74afd566;
  border-radius: 10px;
  background: #123b5d;
  color: #edf6ff;
  font-size: 14px;
  line-height: 1.6;
}
</style>
