<script setup>
import { onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import AuthLayout from '@/components/AuthLayout.vue'
import { apiRequest } from '@/services/api'
const route = useRoute(), router = useRouter()
const loading = ref(true), verified = ref(false), message = ref('Verifying your email?')
onMounted(async () => {
  const { id, hash, expires, signature } = route.query
  // Build only the known API path; never fetch an arbitrary URL supplied by a link.
  await router.replace({ path: '/verify-email' })
  try {
    if (!/^[a-f0-9]{24}$/.test(id || '') || !/^[a-f0-9]{40}$/.test(hash || '') || !/^[0-9]+$/.test(expires || '') || !/^[a-f0-9]{64}$/.test(signature || '')) throw new Error()
    const query = new URLSearchParams({ expires, signature })
    const result = await apiRequest(`/email/verify/${id}/${hash}?${query}`)
    verified.value = true
    message.value = result.message
  } catch {
    message.value = 'This verification link is invalid or expired. Check Application status to request another link.'
  } finally { loading.value = false }
})
</script>
<template>
  <AuthLayout>
    <section class="verification-card" :aria-busy="loading">
      <h1>{{ loading ? 'Verifying email' : verified ? 'Email verified' : 'Verification unavailable' }}</h1>
      <p role="status">{{ message }}</p>
      <RouterLink v-if="!loading" :to="{ name: 'employee-application' }">Check application status</RouterLink>
      <RouterLink v-if="!loading" :to="{ name: 'employee-login' }">Sign in</RouterLink>
    </section>
  </AuthLayout>
</template>
<style scoped>
.verification-card { max-width: 560px; padding: 40px; border-radius: 24px; background: white; box-shadow: 0 20px 80px #14284026; color: #18334a; }
.verification-card a { display: block; margin-top: 20px; }
.verification-card p { line-height: 1.7; }
</style>
