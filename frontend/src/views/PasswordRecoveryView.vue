<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import AuthLayout from '@/components/AuthLayout.vue'
import { useAuthStore } from '@/stores/auth'
import { requestPasswordReset, resetPassword } from '@/services/passwordReset'

const props = defineProps({ reset: Boolean, portal: { type: String, default: 'admin' } })
const accountLabel = computed(() => (props.portal === 'employee' ? 'Employee' : 'Administrator'))
const router = useRouter(),
  auth = useAuthStore()
const email = ref(''),
  resetToken = ref(''),
  password = ref(''),
  confirmation = ref('')
const busy = ref(false),
  error = ref(''),
  message = ref(''),
  showPassword = ref(false),
  showConfirmation = ref(false)
const validLink = computed(
  () => /^[a-f0-9]{64}$/.test(resetToken.value) && /^[^\s@]+@[^\s@]+$/.test(email.value),
)
let referrerMeta = document.querySelector('meta[name="referrer"]')
const previousReferrer = referrerMeta?.getAttribute('content')
const createdMeta = !referrerMeta
if (!referrerMeta) {
  referrerMeta = document.createElement('meta')
  referrerMeta.name = 'referrer'
  document.head.appendChild(referrerMeta)
}
referrerMeta.content = 'no-referrer'
watch(
  () => [props.reset, props.portal],
  ([reset]) => {
    email.value = ''
    resetToken.value = ''
    password.value = ''
    confirmation.value = ''
    error.value = ''
    message.value = ''
    if (reset) {
      const fragment = new URLSearchParams(window.location.hash.slice(1))
      email.value = fragment.get('email') || ''
      resetToken.value = fragment.get('token') || ''
      window.history.replaceState(
        { ...window.history.state, current: window.location.pathname + window.location.search },
        '',
        window.location.pathname + window.location.search,
      )
    }
  },
  { immediate: true },
)
async function submit() {
  if (busy.value) return
  error.value = ''
  message.value = ''
  if (
    props.reset &&
    (!validLink.value || password.value.length < 12 || password.value !== confirmation.value)
  ) {
    error.value = !validLink.value
      ? 'This password reset link is invalid or has expired. Request a new link.'
      : password.value.length < 12
        ? 'Password must contain at least 12 characters.'
        : 'Passwords must match.'
    return
  }
  busy.value = true
  try {
    if (props.reset) {
      const result = await resetPassword(
        props.portal,
        email.value,
        resetToken.value,
        password.value,
        confirmation.value,
      )
      resetToken.value = ''
      password.value = ''
      confirmation.value = ''
      auth.clearSession()
      auth.error = ''
      auth.notice = props.portal === 'employee'
        ? `${result.message} Use your Employee Number and new SLPA Login Password.`
        : result.message
      await router.replace({ name: `${props.portal}-login` })
    } else {
      const result = await requestPasswordReset(props.portal, email.value)
      message.value = result.message
    }
  } catch (failure) {
    error.value =
      failure.status === 429
        ? 'Please wait before trying this password reset request again.'
        : props.reset && failure.status === 422
          ? failure.errors?.password?.[0] ||
            'This password reset link is invalid or has expired. Request a new link.'
          : 'Unable to complete the request. Please try again.'
  } finally {
    busy.value = false
  }
}
onBeforeUnmount(() => {
  resetToken.value = ''
  password.value = ''
  confirmation.value = ''
  if (createdMeta) referrerMeta.remove()
  else if (previousReferrer != null) referrerMeta.content = previousReferrer
})
</script>

<template>
  <AuthLayout class="portal-login recovery-page" :class="`portal-${props.portal}`">
    <div class="login-layout">
      <section class="login-card" aria-labelledby="recovery-title">
        <div class="card-heading">
          <div class="login-card-topline">
            <span class="login-wordmark"><strong>SLPA</strong> HRIS</span
            ><span class="portal-badge">{{ accountLabel.toUpperCase() }} ACCESS</span>
          </div>
          <h1 id="recovery-title">Reset SLPA Login Password</h1>
          <p>
            {{
              reset
                ? `Choose a new password for your ${accountLabel} account.`
                : `Enter the email address associated with your ${accountLabel} account. We will send you a secure password-reset link.`
            }}
          </p>
        </div>
        <div v-if="reset && !validLink" class="recovery-alert is-error" role="alert">
          This password reset link is invalid or has expired.
          <RouterLink :to="{ name: `${props.portal}-forgot-password` }"
            >Request a new link.</RouterLink
          >
        </div>
        <p v-if="message" class="recovery-alert is-success" role="status">{{ message }}</p>
        <p v-if="error" class="recovery-alert is-error" role="alert">{{ error }}</p>
        <form :aria-busy="busy" @submit.prevent="submit">
          <fieldset :disabled="busy || (reset && !validLink)">
            <div v-if="!reset" class="field-group">
              <label for="recovery-email">Email address</label>
              <div class="input-wrap">
                <input
                  id="recovery-email"
                  v-model="email"
                  type="email"
                  autocomplete="email"
                  autocapitalize="none"
                  spellcheck="false"
                  maxlength="254"
                  required
                  :placeholder="`Enter your ${accountLabel} email`"
                />
              </div>
            </div>
            <template v-else>
              <div class="field-group">
                <label for="new-password">New SLPA Login Password</label>
                <div class="input-wrap">
                  <input
                    id="new-password"
                    v-model="password"
                    :type="showPassword ? 'text' : 'password'"
                    autocomplete="new-password"
                    minlength="12"
                    maxlength="128"
                    required
                    aria-describedby="password-policy"
                  /><button
                    class="password-toggle"
                    type="button"
                    :aria-label="showPassword ? 'Hide new password' : 'Show new password'"
                    :aria-pressed="showPassword"
                    aria-controls="new-password"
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
                <p id="password-policy" class="recovery-help">
                  Password must contain at least 12 characters.
                </p>
              </div>
              <div class="field-group">
                <label for="confirm-password">Confirm New SLPA Login Password</label>
                <div class="input-wrap">
                  <input
                    id="confirm-password"
                    v-model="confirmation"
                    :type="showConfirmation ? 'text' : 'password'"
                    autocomplete="new-password"
                    minlength="12"
                    maxlength="128"
                    required
                  /><button
                    class="password-toggle"
                    type="button"
                    :aria-label="
                      showConfirmation ? 'Hide confirmed password' : 'Show confirmed password'
                    "
                    :aria-pressed="showConfirmation"
                    aria-controls="confirm-password"
                    @click="showConfirmation = !showConfirmation"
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
                      <path v-if="showConfirmation" d="m3 3 18 18" />
                    </svg>
                  </button>
                </div>
              </div>
            </template>
            <button class="login-button" type="submit">
              {{
                busy
                  ? reset
                    ? 'Resetting...'
                    : 'Sending...'
                  : reset
                    ? 'Reset Password'
                    : 'Send reset link'
              }}
            </button>
          </fieldset>
        </form>
        <p class="recovery-help">
          Use your SLPA Login Password, not your Gmail password or a Google App Password.
        </p>
        <RouterLink class="portal-switch" :to="{ name: `${props.portal}-login` }"
          >Back to {{ props.portal === 'employee' ? 'Employee' : 'Admin' }} Sign In</RouterLink
        >
        <div class="card-footer">
          <span>Authorized personnel only.<br /><small>Sri Lanka Ports Authority</small></span>
        </div>
      </section>
    </div>
  </AuthLayout>
</template>

<style scoped>
.recovery-page.login-page {
  height: auto;
  min-height: 100dvh;
  overflow: visible;
  padding-block: 24px;
}
.recovery-page :deep(.auth-background) {
  position: fixed;
  height: 100dvh;
}
.recovery-page .login-card {
  padding: 24px 28px;
  background: rgba(5, 38, 88, 0.96);
}
.recovery-page .portal-switch {
  display: inline-block;
  color: #f1d58d;
  font-size: 14px;
  font-weight: 600;
  margin-bottom: 20px;
  text-underline-offset: 3px;
}
.recovery-page .portal-switch:hover {
  color: #fff0c4;
}
.recovery-page h1 {
  font-size: clamp(25px, 2.4vw, 30px);
  line-height: 1.25;
}
.recovery-page .card-heading > p {
  color: #e1edf8;
  font-size: 14px;
  line-height: 1.65;
}
.recovery-page fieldset {
  border: 0;
  margin: 0;
  padding: 0;
  min-width: 0;
}
.recovery-page .input-wrap {
  height: 50px;
  min-height: 50px;
}
.recovery-page input {
  padding-left: 14px;
  min-width: 0;
}
.recovery-page .field-group {
  margin-bottom: 18px;
}
.recovery-alert {
  padding: 12px 14px;
  border: 1px solid;
  border-radius: 10px;
  font-size: 14px;
  line-height: 1.6;
  margin: 0 0 18px;
}
.recovery-alert.is-success {
  background: #eaf7f0;
  border-color: #8fceb5;
  color: #205b42;
}
.recovery-alert.is-error {
  background: #fff0f2;
  border-color: #e8b3bd;
  color: #8e3043;
}
.recovery-alert a {
  color: inherit;
  font-weight: 600;
  text-decoration: underline;
}
.recovery-help {
  color: #e1edf8;
  font-size: 13px;
  line-height: 1.6;
  margin: 10px 0 16px;
}
.recovery-page :focus-visible {
  outline: 3px solid #f1d58d;
  outline-offset: 3px;
}
@media (max-width: 640px) {
  .recovery-page .login-card {
    padding: 22px 20px;
  }
}
</style>
