<script setup>
import { ref, onMounted, onBeforeUnmount, nextTick } from 'vue'
import { useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import AdminSidebar from './AdminSidebar.vue'
import AdminTopbar from './AdminTopbar.vue'
import '@/assets/admin.css'
import '@/assets/admin-refinements.css'
defineProps({ title: { type: String, default: 'Dashboard' } })
const auth = useAuthStore(),
  router = useRouter()
const collapsed = ref(false),
  open = ref(false),
  mobile = ref(false),
  frame = ref(null)
let media
function resize() {
  mobile.value = media.matches
  open.value = false
}
function keyboard(event) {
  if (event.key === 'Escape' && open.value) close()
}
onMounted(() => {
  media = window.matchMedia('(max-width:1000px)')
  resize()
  media.addEventListener('change', resize)
  window.addEventListener('keydown', keyboard)
})
onBeforeUnmount(() => {
  media?.removeEventListener('change', resize)
  window.removeEventListener('keydown', keyboard)
})
function toggle() {
  if (mobile.value) open.value = !open.value
  else collapsed.value = !collapsed.value
}
async function close() {
  if (!open.value) return
  open.value = false
  await nextTick()
  frame.value?.querySelector('.admin-nav-toggle')?.focus()
}
async function logout() {
  const loginRoute = auth.user.role + '-login'
  await auth.logout()
  await router.replace({ name: loginRoute })
}
</script>
<template>
  <div class="admin-workspace" :class="{ 'is-collapsed': collapsed && !mobile }">
    <a class="admin-skip-link" href="#admin-content">Skip to content</a
    ><button
      v-if="open"
      class="admin-drawer-scrim"
      aria-label="Close navigation"
      tabindex="-1"
      @click="close"
    ></button
    ><AdminSidebar
      :collapsed="collapsed && !mobile"
      :open="open"
      :email="auth.user?.email"
      :loading="auth.loading"
      @close="close"
      @logout="logout"
    />
    <div ref="frame" class="admin-main-frame" :inert="open">
      <AdminTopbar
        :title="title"
        :email="auth.user?.email"
        :collapsed="collapsed"
        :open="open"
        :mobile="mobile"
        @toggle="toggle"
      />
      <main id="admin-content" class="admin-content" tabindex="-1">
        <div class="admin-content-inner">
          <slot />
          <footer class="admin-workspace-footer">
            <span>Sri Lanka Ports Authority</span><span>HRIS · Letter Request System</span>
          </footer>
        </div>
      </main>
    </div>
  </div>
</template>
