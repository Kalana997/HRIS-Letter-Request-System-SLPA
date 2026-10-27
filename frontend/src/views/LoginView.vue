<script setup>
import { computed, ref, nextTick, watch, onBeforeUnmount } from 'vue'
import { useRouter } from 'vue-router'
import { useAuthStore, dashboardFor } from '@/stores/auth'
import EmployeeLoginCard from '@/components/EmployeeLoginCard.vue'
import AuthLayout from '@/components/AuthLayout.vue'
import { apiRequest } from '@/services/api'
const auth = useAuthStore()
auth.verificationRequired = false
const props = defineProps({ portal: { type: String, required: true } })
const router = useRouter()
const email = ref('')
const employee_number = ref('')
const identifierMissing = computed(() => !(props.portal === 'employee' ? employee_number.value : email.value).trim())
const employeeNumberInvalid = computed(() => !/^[A-Z][A-Z0-9]{4,5}$/.test(employee_number.value))
const verificationMessage = ref('')
const password = ref('')
const showPassword = ref(false)
const submitted = ref(false)
const success = ref(false)
const emailInput = ref(null)
const employeeNumberInput = ref(null)
const passwordInput = ref(null)
watch(email, () => {
  verificationMessage.value = ''
  auth.verificationRequired = false
})
watch(
  () => props.portal,
  () => {
    email.value = ''
    employee_number.value = ''
    password.value = ''
    showPassword.value = false
    submitted.value = false
    success.value = false
    verificationMessage.value = ''
    auth.error = ''
  },
)
async function submit() {
  if (auth.loading || success.value) return
  // Autofill can update the inputs without emitting events for v-model.
  if (props.portal === 'employee') {
    const value = employeeNumberInput.value?.value ?? employee_number.value
    employee_number.value = value.includes('@') ? '' : value.trim().toUpperCase()
  } else {
    email.value = emailInput.value?.value ?? email.value
  }
  password.value = passwordInput.value?.value ?? password.value
  submitted.value = true
  if (identifierMissing.value || !password.value) {
    auth.error = props.portal === 'employee' ? 'Please enter your Employee Number and SLPA Login Password.' : 'Please enter your email and password.'
    await nextTick()
    const input = identifierMissing.value ? (props.portal === 'employee' ? employeeNumberInput.value : emailInput.value) : passwordInput.value
    input?.focus()
    return
  }
  if (props.portal === 'employee' && employeeNumberInvalid.value) {
    auth.error = 'Employee number must be 5–6 characters, start with a capital English letter, and contain only letters and digits.'
    await nextTick()
    employeeNumberInput.value?.focus()
    return
  }
  await auth.login(props.portal === 'employee' ? employee_number.value : email.value, password.value, props.portal)
  if (auth.isAuthenticated) {
    success.value = true
    await router.replace({ name: dashboardFor(auth.user.role) })
  }
  password.value = ''
  showPassword.value = false
  submitted.value = false
}
const otp = ref('')
const otpAction = ref('')
const clock = ref(Date.now())
const timer = setInterval(() => {
  clock.value = Date.now()
}, 1000)
const resendSeconds = computed(
  () => Math.max(0, Math.ceil((Date.parse(auth.challenge?.resend_at) - clock.value) / 1000)) || 0,
)
const expirySeconds = computed(
  () => Math.max(0, Math.ceil((Date.parse(auth.challenge?.expires_at) - clock.value) / 1000)) || 0,
)
onBeforeUnmount(() => {
  clearInterval(timer)
  otp.value = ''
  password.value = ''
  auth.challenge = null
})
watch(
  () => props.portal,
  () => {
    auth.challenge = null
    otp.value = ''
  },
)
async function verifyCode() {
  if (props.portal !== 'admin') return
  if (auth.loading) return
  if (!/^[0-9]{6}$/.test(otp.value)) {
    auth.error = 'Enter the six-digit verification code.'
    return
  }
  otpAction.value = 'verify'
  const pending = auth.verifyOtp(otp.value, props.portal)
  otp.value = ''
  const user = await pending
  otpAction.value = ''
  if (user) {
    success.value = true
    await router.replace({ name: dashboardFor(user.role) })
  }
}
async function resendVerification() {
  if (props.portal !== 'admin' || auth.loading || !email.value.trim() || !password.value) return
  auth.loading = true
  auth.error = ''
  try {
    await apiRequest('/email/verification/resend', {
      method: 'POST',
      body: { email: email.value.trim().toLowerCase(), password: password.value },
    })
    verificationMessage.value = 'If verification is required, a verification email has been sent. Please check your inbox.'
  } catch (failure) {
    auth.error = failure.message
  } finally {
    password.value = ''
    auth.loading = false
  }
}
function restart() {
  auth.challenge = null
  auth.error = ''
  otp.value = ''
}
async function resendCode() {
  if (props.portal !== 'admin' || auth.loading || resendSeconds.value > 0) return
  otp.value = ''
  otpAction.value = 'resend'
  await auth.resendOtp()
  otpAction.value = ''
}
</script>
<template>
  <AuthLayout class="portal-login" :class="`portal-${portal}`">
    <div class="login-layout">
      <component
        :is="portal === 'employee' ? EmployeeLoginCard : 'section'"
        class="login-card"
        aria-labelledby="login-title"
      >
        <div class="card-heading">
          <div class="login-card-topline">
            <span class="login-wordmark">
              <svg
                v-if="portal === 'admin'"
                class="login-admin-icon"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="1.5"
                aria-hidden="true"
              >
                <path d="m12 3 8 3v6c0 5-8 9-8 9s-8-4-8-9V6l8-3Z" />
                <path d="m8 12 3 3 5-6" />
              </svg>
              <strong>SLPA</strong> HRIS
            </span>
            <span class="portal-badge">{{
              portal === 'admin' ? 'ADMINISTRATOR ACCESS' : 'EMPLOYEE ACCESS'
            }}</span>
          </div>
          <h1 id="login-title">
            {{
              portal === 'admin' && auth.challenge
                ? 'Verify your sign-in'
                : portal === 'employee'
                  ? 'Employee sign in'
                  : 'Admin sign in'
            }}
          </h1>
          <p>
            {{
              portal === 'employee'
                ? 'Sign in to request and track your service letters.'
                : 'Sign in to review accounts and letter requests.'
            }}
          </p>
        </div>
        <form v-if="portal === 'employee' || !auth.challenge" :key="portal" :autocomplete="portal === 'employee' ? 'off' : 'on'" novalidate :aria-busy="auth.loading" @submit.prevent="submit">
          <fieldset :disabled="auth.loading || success">
            <div class="field-group">
              <label :for="portal === 'employee' ? 'employee-number' : 'email'">{{ portal === 'employee' ? 'Employee Number' : 'Email address' }}</label>
              <div class="input-wrap">
                <svg
                  viewBox="0 0 24 24"
                  fill="none"
                  stroke="currentColor"
                  stroke-width="1.6"
                  aria-hidden="true"
                >
                  <circle cx="12" cy="8" r="3.5" />
                  <path d="M5 21v-2a7 7 0 0 1 14 0v2" /></svg
                ><input
                  v-if="portal === 'employee'"
                  id="employee-number"
                  ref="employeeNumberInput"
                  v-model="employee_number"
                  name="employee_number"
                  type="text"
                  maxlength="6"
                  pattern="[A-Z][A-Z0-9]{4,5}"
                  autocomplete="off"
                  autocapitalize="characters"
                  spellcheck="false"
                  placeholder="Enter your Employee Number"
                  required
                  :aria-invalid="submitted && employeeNumberInvalid"
                  :aria-describedby="submitted && employeeNumberInvalid ? 'identifier-error' : undefined"
                  @input="employee_number = $event.target.value.includes('@') ? '' : $event.target.value.toUpperCase()"
                /><input
                  v-else
                  id="email"
                  type="email"
                  name="email"
                  ref="emailInput"
                  v-model="email"
                  autocomplete="username"
                  autocapitalize="none"
                  spellcheck="false"
                  placeholder="Enter your email"
                  required
                  :aria-invalid="submitted && !email.trim()"
                  :aria-describedby="submitted && !email.trim() ? 'identifier-error' : undefined"
                />
              </div>
              <p v-if="submitted && identifierMissing" id="identifier-error" class="field-error">
                {{ props.portal === 'employee' ? 'Employee Number is required.' : 'Email address is required.' }}
              </p>
              <p v-else-if="submitted && portal === 'employee' && employeeNumberInvalid" id="identifier-error" class="field-error">
                Use 5–6 letters or digits, starting with a capital English letter.
              </p>
            </div>
            <div class="field-group">
              <label for="password">SLPA Login Password</label>
              <div class="input-wrap">
                <svg
                  viewBox="0 0 24 24"
                  fill="none"
                  stroke="currentColor"
                  stroke-width="1.6"
                  aria-hidden="true"
                >
                  <rect x="5" y="10" width="14" height="11" rx="2" />
                  <path d="M8 10V7a4 4 0 0 1 8 0v3" />
                  <path d="M12 14v3" /></svg
                ><input
                  id="password"
                  name="password"
                  ref="passwordInput"
                  v-model="password"
                  :type="showPassword ? 'text' : 'password'"
                  autocomplete="current-password"
                  placeholder="Enter your password"
                  required
                  :aria-invalid="submitted && !password"
                  :aria-describedby="submitted && !password ? 'password-error' : undefined"
                /><button
                  class="password-toggle"
                  type="button"
                  :aria-label="showPassword ? 'Hide password' : 'Show password'"
                  :aria-pressed="showPassword"
                  aria-controls="password"
                  @click="showPassword = !showPassword"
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
                    <path v-if="showPassword" d="m3 3 18 18" />
                  </svg>
                </button>
              </div>
              <p v-if="submitted && !password" id="password-error" class="field-error">
                Password is required.
              </p>
              <RouterLink class="forgot-password-link" :to="{ name: `${portal}-forgot-password` }"
                >Forgot SLPA Login Password?</RouterLink
              >
            </div>
            <p v-if="auth.notice" class="auth-success-alert" role="status">
              {{ auth.notice }}
            </p>
            <div class="error-area" aria-live="polite" aria-atomic="true">
              <p v-if="auth.error" class="error-message">{{ auth.error }}</p>
            </div>
            <button
              class="login-button"
              :class="{ 'is-loading': auth.loading, 'is-success': success }"
              type="submit"
            >
              <span v-if="auth.loading" class="spinner" aria-hidden="true"></span
              ><span v-else-if="success" aria-hidden="true">✓</span
              ><span>{{
                success ? 'Signed in' : auth.loading ? 'Signing you in…' : 'Sign In'
              }}</span
              ><span v-if="!auth.loading && !success" class="button-arrow" aria-hidden="true"
                >→</span
              >
            </button>
          </fieldset>
          <p v-if="success || auth.loading" class="sign-in-status" role="status">
            {{
              success
                ? 'Sign-in complete. Opening your dashboard.'
                : auth.loading
                  ? 'Verifying your account securely…'
                  : 'Use your SLPA staff account to continue.'
            }}
          </p>
        </form>
        <form v-else-if="portal === 'admin'" class="otp-form" :aria-busy="auth.loading" @submit.prevent="verifyCode">
          <p role="status">Verification code sent to: {{ auth.challenge.masked_email }}</p>
          <div class="field-group">
            <label for="otp">Six-digit verification code</label>
            <div class="input-wrap">
              <input
                id="otp"
                v-model="otp"
                inputmode="numeric"
                pattern="[0-9]{6}"
                maxlength="6"
                autocomplete="one-time-code"
                :disabled="auth.loading"
                required
              />
            </div>
          </div>
          <p class="sign-in-status" role="status">
            {{
              expirySeconds > 0
                ? `Code expires in ${Math.floor(expirySeconds / 60)}:${String(expirySeconds % 60).padStart(2, '0')}`
                : 'Verification code expired. Request a new code.'
            }}
          </p>
          <p v-if="auth.error" class="error-message" role="alert">{{ auth.error }}</p>
          <button
            class="login-button"
            type="submit"
            :disabled="auth.loading || expirySeconds === 0"
          >
            {{ auth.loading && otpAction === 'verify' ? 'Verifying...' : 'Verify and sign in' }}
          </button>
          <button
            class="otp-secondary otp-resend"
            type="button"
            :disabled="auth.loading || resendSeconds > 0"
            @click="resendCode"
          >
            {{
              auth.loading && otpAction === 'resend'
                ? 'Sending...'
                : resendSeconds > 0
                  ? `Resend code in ${resendSeconds}s`
                  : 'Resend code'
            }}
          </button>
          <button class="otp-secondary" type="button" :disabled="auth.loading" @click="restart">
            Use email and password again
          </button>
        </form>
        <div
          v-if="portal === 'admin' && !auth.challenge && auth.verificationRequired"
          class="verification-resend verification-required"
        >
          <strong>Email verification required</strong>
          <p>Please verify your email address before signing in.</p>
          <p v-if="verificationMessage" class="auth-success-alert" role="status">
            {{ verificationMessage }}
          </p>
          <button
            class="verification-button"
            type="button"
            :disabled="auth.loading || !email.trim() || !password"
            @click="resendVerification"
          >
            {{ auth.loading ? 'Sending...' : 'Resend verification email' }}
          </button>
          <p class="sign-in-status">To resend, enter your email and password above.</p>
        </div>
        <div v-if="portal === 'employee'" class="registration-invitation">
          <span>New employee?</span>
          <RouterLink :to="{ name: 'employee-register' }">Create an account</RouterLink>
        </div>
        <RouterLink
          v-if="portal === 'employee'"
          class="application-status-link"
          :to="{ name: 'employee-application' }"
          >Check application status</RouterLink
        >
        <RouterLink
          class="portal-switch"
          :to="{ name: portal === 'employee' ? 'admin-login' : 'employee-login' }"
        >
          {{ portal === 'employee' ? 'Switch to admin sign in' : 'Switch to employee sign in' }}
        </RouterLink>
        <RouterLink class="access-back" to="/">Back to access selection</RouterLink>
        <div class="card-footer">
          <svg
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="1.5"
            aria-hidden="true"
          >
            <path d="m12 3 8 3v6c0 5-8 9-8 9s-8-4-8-9V6l8-3Z" />
            <path d="m8 12 3 3 5-6" /></svg
          ><span>Authorized personnel only.<br /><small>Sri Lanka Ports Authority</small></span>
        </div>
      </component>
    </div>
  </AuthLayout>
</template>

<style scoped>
.otp-secondary {
  appearance: none;
  display: block;
  width: 100%;
  min-height: 44px;
  margin-top: 12px;
  padding: 10px 14px;
  border: 1px solid #d0eaff40;
  border-radius: 10px;
  background: #09243e80;
  color: #e1edf8;
  font: inherit;
  font-size: 13px;
  line-height: 22px;
  text-align: center;
  font-variant-numeric: tabular-nums;
  cursor: pointer;
  transition:
    background-color 150ms ease,
    border-color 150ms ease;
}
.otp-secondary:hover:not(:disabled) {
  background: #174770b3;
  border-color: #d0eaff80;
}
.otp-secondary:disabled {
  background: #09243e66;
  border-color: #d0eaff26;
  color: #b2c5d9;
  opacity: 1;
  cursor: not-allowed;
}
.otp-secondary:focus-visible {
  outline: 3px solid #f1d58d;
  outline-offset: 3px;
}
.forgot-password-link {
  display: block;
  margin-top: 9px;
  text-align: right;
  color: #f1d58d;
  font-size: 13px;
  text-underline-offset: 4px;
}
.forgot-password-link:hover {
  color: #ffffff;
}
.forgot-password-link:focus-visible,
.verification-button:focus-visible {
  outline: 3px solid #f1d58d;
  outline-offset: 3px;
}
.auth-success-alert {
  padding: 12px 14px;
  border: 1px solid #8fceb5;
  border-radius: 9px;
  background: #eaf7f0;
  color: #205b42;
  font-size: 13px;
  line-height: 1.6;
  text-shadow: none;
}
.verification-required {
  margin-top: 16px;
  padding: 14px;
  border: 1px solid #d6b75e70;
  border-radius: 10px;
  background: #ffffff08;
  color: #ffffff;
  font-size: 13px;
  line-height: 1.6;
}
.verification-required p {
  margin: 6px 0 12px;
}
.verification-button {
  padding: 10px 14px;
  border: 1px solid #ffffff59;
  border-radius: 8px;
  background: transparent;
  color: #ffffff;
  font: inherit;
  font-size: 13px;
  cursor: pointer;
}
.verification-button:hover:not(:disabled) {
  background: #ffffff14;
}
.verification-button:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}
.application-status-link {
  align-self: center;
  margin: 0 0 14px;
  color: #c4d9ee;
  font-size: 12px;
  text-align: center;
  text-underline-offset: 4px;
}
.portal-login.login-page {
  height: auto;
  min-height: 100dvh;
  overflow: visible;
  padding-block: 20px;
}
.portal-login :deep(.auth-background) {
  position: fixed;
  height: 100dvh;
}
.portal-login.portal-employee :deep(.login-card),
.portal-login.portal-admin :deep(.login-card) {
  padding: 24px 28px;
  border-radius: 20px;
  border: 1px solid #d0eaff59;
  border-top-color: #e2f3ff80;
  background: linear-gradient(145deg, #0c3760b3, #051935c4);
  backdrop-filter: blur(10px) saturate(110%);
  -webkit-backdrop-filter: blur(10px) saturate(110%);
  box-shadow:
    0 20px 55px #00152d4d,
    inset 0 1px 0 #ffffff1f;
}
.portal-login :deep(.login-card:focus-within) {
  border-color: #d0eaff8c;
  box-shadow:
    0 20px 55px #00152d4d,
    0 0 0 1px #ffffff12;
}
.portal-login :deep(.card-heading),
.portal-login :deep(label),
.portal-login :deep(.card-footer) {
  text-shadow: 0 1px 3px #00152d66;
}
.portal-login :deep(.card-heading h1) {
  font-size: clamp(26px, 3vw, 32px);
  letter-spacing: -0.025em;
  line-height: 1.2;
}
.portal-login :deep(.card-heading > p) {
  font-size: 14px;
  line-height: 1.6;
  color: #e1edf8;
}
.portal-login :deep(.input-wrap) {
  height: 48px;
  min-height: 48px;
  border-radius: 10px;
  background: #09243ee6;
  border-color: #d0eaff40;
}
.portal-login :deep(.input-wrap:focus-within) {
  background: #09243ef5;
  border-color: var(--login-accent);
}
.portal-login :deep(.login-button) {
  height: 48px;
  min-height: 48px;
  border-radius: 10px;
}
.registration-invitation {
  display: flex;
  justify-content: center;
  flex-wrap: wrap;
  gap: 8px;
  margin: 16px 0 12px;
  color: #d2e0ef;
  font-size: 14px;
}
.registration-invitation a {
  color: #9ae4ff;
  font-weight: 650;
  text-underline-offset: 4px;
}
.registration-invitation a:hover {
  color: #fff;
}
.portal-switch {
  align-self: center;
  margin: 8px 0 14px;
  color: #e1edf8;
  font-size: 12px;
  text-underline-offset: 4px;
  text-align: center;
}
.portal-switch:hover {
  color: #fff;
}
.portal-login :deep(.access-back) {
  font-size: 12px;
  color: #d2e0ef;
  margin-bottom: 16px;
}
.portal-login :deep(.error-message) {
  margin-block: 8px 12px;
}
.portal-login :deep(.card-heading) {
  margin-bottom: 16px;
}
.portal-login :deep(.login-card-topline) {
  margin-bottom: 14px;
}
.portal-login :deep(.card-heading::after) {
  margin-top: 12px;
}
.portal-login :deep(.password-toggle) {
  height: 44px;
}
.portal-login :deep(.error-area:not(:has(.error-message))) {
  margin: 0;
}
.portal-login :deep(.card-footer) {
  padding-top: 12px;
  font-size: 12px;
}
@media (max-width: 480px) {
  .portal-login.portal-employee :deep(.login-card),
  .portal-login.portal-admin :deep(.login-card) {
    padding: 22px 20px;
    background: linear-gradient(145deg, #0c3760d9, #051935e6);
  }
}
@supports not ((backdrop-filter: blur(10px)) or (-webkit-backdrop-filter: blur(10px))) {
  .portal-login.portal-employee :deep(.login-card),
  .portal-login.portal-admin :deep(.login-card) {
    background: #0b2c4ff5;
  }
}
</style>
