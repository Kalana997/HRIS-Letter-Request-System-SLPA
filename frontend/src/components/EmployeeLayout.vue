<script setup>
import { ref, nextTick, onMounted, onBeforeUnmount } from 'vue'
import { useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import AdminIcon from './admin/AdminIcon.vue'
import NotificationBell from '@/components/NotificationBell.vue'
import { useEmployeePhoto } from '@/composables/useEmployeePhoto'
import logo from '@/assets/images/slpa-official-transparent.png'
import '@/assets/admin.css'
import '@/assets/admin-refinements.css'
defineProps({ title: String, subtitle: String })
const auth = useAuthStore(), router = useRouter(), open = ref(false), sidebar = ref(null), toggle = ref(null)
const { photo, initials, photoAlt, discardPhoto } = useEmployeePhoto()
const navigation = [['Dashboard','/employee/dashboard','dashboard'],['Request New Letter','/employee/requests/new','document'],['My Requests','/employee/requests','document'],['Notifications','/employee/notifications','notifications']]
async function showNavigation() { open.value = true; await nextTick(); sidebar.value?.querySelector('button')?.focus() }
async function closeNavigation() { open.value = false; await nextTick(); toggle.value?.focus() }
function keyboard(event) {
  if (!open.value) return
  if (event.key === 'Escape') closeNavigation()
  if (event.key !== 'Tab') return
  const items = [...sidebar.value.querySelectorAll('a,button:not(:disabled)')], first = items[0], last = items.at(-1)
  if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus() }
  else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus() }
}
let navigationMedia
function resizeNavigation() {
  if (navigationMedia.matches || !open.value) return
  open.value = false
  nextTick(() => document.getElementById('employee-content')?.focus())
}
onMounted(() => {
  navigationMedia = window.matchMedia('(max-width: 1000px)')
  navigationMedia.addEventListener('change', resizeNavigation)
})
onBeforeUnmount(() => navigationMedia?.removeEventListener('change', resizeNavigation))
async function logout() { await auth.logout(); await router.replace({ name: 'employee-login' }) }
</script>
<template>
  <div class="admin-workspace employee-workspace">
    <a class="admin-skip-link" href="#employee-content">Skip to content</a>
    <button v-if="open" class="admin-drawer-scrim" aria-label="Close navigation" tabindex="-1" @click="closeNavigation"></button>
    <aside ref="sidebar" id="employee-sidebar" class="admin-sidebar" :class="{ 'is-open': open }" :role="open ? 'dialog' : undefined" :aria-modal="open ? true : undefined" aria-label="Employee navigation" @keydown="keyboard">
      <button class="admin-drawer-close admin-icon-button" aria-label="Close navigation" @click="closeNavigation"><AdminIcon name="close" /></button>
      <RouterLink class="admin-brand" to="/employee/dashboard" @click="open = false"><img class="admin-brand-logo" :src="logo" alt="Sri Lanka Ports Authority" /><span><strong>SLPA <span>HRIS</span></strong><small>Letter Request System</small></span></RouterLink>
      <p class="admin-nav-caption">EMPLOYEE WORKSPACE</p>
      <nav aria-label="Employee sections"><RouterLink v-for="[label,path,icon] in navigation" :key="path" class="admin-nav-link" :to="path" @click="open = false"><AdminIcon :name="icon" /><span>{{ label }}</span></RouterLink></nav>
      <div class="admin-sidebar-bottom"><div class="admin-session"><img v-if="photo" class="employee-avatar sidebar-avatar" :src="photo" :alt="photoAlt" @error="discardPhoto" /><span v-else class="admin-session-avatar sidebar-avatar" aria-hidden="true">{{ initials }}</span><div class="employee-account-details"><small>CURRENT ACCOUNT</small><strong>Employee</strong><span>{{ auth.user?.employee?.emp_no || 'Employee' }}</span></div></div><button class="admin-signout" :disabled="auth.loading" @click="logout"><AdminIcon name="logout" />{{ auth.loading ? 'Signing out…' : 'Sign Out' }}</button></div>
    </aside>
    <div class="admin-main-frame" :inert="open"><header class="admin-topbar"><div class="admin-topbar-heading"><button ref="toggle" class="admin-icon-button employee-menu" aria-label="Open navigation" aria-controls="employee-sidebar" :aria-expanded="open" @click="showNavigation"><AdminIcon name="menu" /></button><div><h1>{{ title }}</h1><p>{{ subtitle }}</p></div></div><div class="employee-header-actions"><NotificationBell role="employee" /><div class="employee-header-profile"><img v-if="photo" class="employee-avatar header-avatar" :src="photo" :alt="photoAlt" @error="discardPhoto" /><span v-else class="employee-avatar header-avatar avatar-initials" aria-hidden="true">{{ initials }}</span><div class="employee-header-details"><strong>Employee</strong><span>{{ auth.user?.employee?.emp_no || 'Employee account' }}</span></div></div></div></header><main id="employee-content" class="admin-content" tabindex="-1"><div class="admin-content-inner"><slot /><footer class="admin-workspace-footer"><span>Sri Lanka Ports Authority</span><span>HRIS · Employee Letter Requests</span></footer></div></main></div>
  </div>
</template>
<style scoped>
.employee-avatar { display:block; flex-shrink:0; border-radius:50%; object-fit:cover; object-position:center; border:2px solid rgba(255,255,255,.18); }
.sidebar-avatar { width:48px; height:48px; flex-shrink:0; border-radius:50%; }
.header-avatar { width:38px; height:38px; }
.avatar-initials { display:grid; place-items:center; background:#e8f0f8; color:#244d74; font-size:12px; font-weight:600; }
.employee-header-actions, .employee-header-profile { display:flex; align-items:center; gap:12px; flex-shrink:0; }
.employee-header-details { display:grid; gap:3px; max-width:110px; font-size:12px; color:#24405b; }
.employee-header-details span { font-size:11px; color:#64748b; }
.employee-account-details { min-width:0; }
.employee-account-details > span, .employee-header-details span { overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.admin-topbar-heading { min-width:0; }
@media(max-width:640px) { .employee-header-details { display:none; } .employee-header-actions { gap:8px; } .admin-topbar-heading p { display:none; } }
.employee-menu { display:none; }
.admin-session > div > span { font-size:12px; color:#aac0d7; }
@media(max-width:1000px) { .employee-menu { display:grid; } }
@media(max-width:640px) { .admin-topbar h1 { font-size:20px; } }
</style>
