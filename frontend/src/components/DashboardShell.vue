<script setup>
import { useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
defineProps({
  title: { type: String, required: true },
  description: { type: String, required: true },
  roleLabel: { type: String, required: true },
})
const auth = useAuthStore()
const router = useRouter()
async function logout() {
  const loginRoute = `${auth.user.role}-login`
  await auth.logout()
  await router.replace({ name: loginRoute })
}
</script>
<template>
  <main class="dashboard-page">
    <header class="dashboard-header">
      <a class="dashboard-brand" href="/"
        >⚓ <span>SLPA <b>HRIS</b><small>LETTER REQUEST SYSTEM</small></span></a
      >
      <div class="dashboard-account">
        <span class="role-pill">{{ roleLabel }}</span
        ><button class="logout-button" :disabled="auth.loading" @click="logout">
          {{ auth.loading ? 'Signing out…' : 'Sign out' }}
        </button>
      </div>
    </header>
    <section class="dashboard-content">
      <p class="eyebrow">YOUR SLPA WORKSPACE</p>
      <h1>{{ title }}</h1>
      <p class="dashboard-greeting">Welcome, {{ auth.user?.role === 'employee' ? (auth.user?.employee?.full_name || auth.user?.employee?.emp_no || 'Employee') : auth.user?.username }}.</p>
      <p class="dashboard-description">{{ description }}</p>
      <div class="placeholder-card">
        <span class="placeholder-icon" aria-hidden="true">↗</span>
        <div>
          <span class="role-pill">COMING SOON</span>
          <h2>Your workspace is taking shape</h2>
          <p>The letter request features will be available here in a future update.</p>
        </div>
      </div>
      <p class="dashboard-note">
        You are signed in with your verified {{ roleLabel.toLowerCase() }} account.
      </p>
    </section>
    <footer class="dashboard-footer">
      Sri Lanka Ports Authority <span>People · Ports · Progress</span>
    </footer>
  </main>
</template>
