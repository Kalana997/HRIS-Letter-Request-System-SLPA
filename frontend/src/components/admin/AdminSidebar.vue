<script setup>
import { ref, watch, nextTick } from 'vue'
import AdminIcon from './AdminIcon.vue'
import slpaLogo from '@/assets/images/slpa-official-transparent.png'
import { adminNavigation } from './navigation'
const props = defineProps({ collapsed: Boolean, open: Boolean, email: String, loading: Boolean })
const emit = defineEmits(['close', 'logout'])
const sidebar = ref(null)
function focusDrawer() {
  if (props.open && !sidebar.value?.contains(document.activeElement)) {
    sidebar.value?.querySelector('button')?.focus()
  }
}
watch(
  () => props.open,
  async (open) => {
    if (open) {
      await nextTick()
      await new Promise((resolve) => requestAnimationFrame(resolve))
      if (!props.open) return
      focusDrawer()
    }
  },
)
function keyboard(event) {
  if (!props.open) return
  if (event.key === 'Escape') {
    emit('close')
    return
  }
  if (event.key !== 'Tab') return
  const items = [...sidebar.value.querySelectorAll('a,button:not(:disabled)')]
  const first = items[0],
    last = items.at(-1)
  if (event.shiftKey && document.activeElement === first) {
    event.preventDefault()
    last.focus()
  } else if (!event.shiftKey && document.activeElement === last) {
    event.preventDefault()
    first.focus()
  }
}
</script>
<template>
  <aside
    id="admin-sidebar"
    ref="sidebar"
    class="admin-sidebar"
    :class="{ 'is-open': open }"
    :role="open ? 'dialog' : undefined"
    :aria-modal="open ? true : undefined"
    aria-label="Administrator navigation"
    @keydown="keyboard"
    @transitionend.self="focusDrawer"
  >
    <button
      class="admin-drawer-close admin-icon-button"
      aria-label="Close navigation"
      @click="emit('close')"
    >
      <AdminIcon name="close" />
    </button>
    <RouterLink
      class="admin-brand"
      to="/admin/dashboard"
      aria-label="SLPA HRIS dashboard"
      @click="emit('close')"
      ><img class="admin-brand-logo" :src="slpaLogo" alt="Sri Lanka Ports Authority" />
      <span class="admin-sidebar-label"
        ><strong>SLPA <span>HRIS</span></strong
        ><small>Letter Request System</small></span
      ></RouterLink
    >
    <p class="admin-nav-caption admin-sidebar-label">WORKSPACE</p>
    <nav aria-label="Admin sections">
      <RouterLink
        v-for="item in adminNavigation"
        :key="item.path"
        :to="item.path"
        class="admin-nav-link"
        :title="collapsed ? item.label : undefined"
        @click="emit('close')"
        ><AdminIcon :name="item.icon" /><span class="admin-sidebar-label">{{ item.label }}</span
        ><span v-if="collapsed" class="admin-sr-only">{{ item.label }}</span></RouterLink
      >
    </nav>
    <div class="admin-sidebar-bottom">
      <div class="admin-session" :title="collapsed ? email || 'Administrator account' : undefined">
        <span class="admin-session-avatar" aria-hidden="true">AD</span>
        <div class="admin-sidebar-label">
          <small>CURRENT ACCOUNT</small><strong>Administrator</strong>
          <span :title="email || undefined">{{ email || 'Administrator account' }}</span>
        </div>
        <span v-if="collapsed" class="admin-sr-only"
          >Signed in as Administrator, {{ email || 'Administrator account' }}</span
        >
      </div>
      <button
        class="admin-signout"
        :disabled="loading"
        :title="collapsed ? 'Sign Out' : undefined"
        @click="emit('logout')"
      >
        <AdminIcon name="logout" /><span class="admin-sidebar-label">{{
          loading ? 'Signing out…' : 'Sign Out'
        }}</span
        ><span v-if="collapsed" class="admin-sr-only">Sign Out</span>
      </button>
    </div>
  </aside>
</template>
