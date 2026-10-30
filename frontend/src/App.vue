<script setup>
import { RouterView } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
const auth = useAuthStore()
function retrySession() {
  window.location.reload()
}
</script>
<template>
  <main v-if="auth.token && !auth.isAuthenticated && auth.error" class="session-retry" role="alert">
    <h1>Unable to restore your session</h1>
    <p>{{ auth.error }}</p>
    <button type="button" @click="retrySession">Try again</button>
  </main>
  <RouterView v-else />
</template>
<style scoped>
.session-retry { max-width: 520px; margin: 15vh auto; padding: 32px; color: #15354b; background: white; border: 1px solid #bfd0dc; border-radius: 16px; }
.session-retry h1 { font-size: 22px; }
.session-retry button { padding: 12px 20px; border: 0; border-radius: 8px; background: #0876b9; color: white; cursor: pointer; }
</style>
