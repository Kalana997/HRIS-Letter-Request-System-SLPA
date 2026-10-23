<script setup>
import AdminIcon from './AdminIcon.vue'
import NotificationBell from '@/components/NotificationBell.vue'
defineProps({
  title: String,
  email: String,
  collapsed: Boolean,
  open: Boolean,
  mobile: Boolean,
})
defineEmits(['toggle'])
</script>
<template>
  <header class="admin-topbar">
    <div class="admin-topbar-heading">
      <button
        class="admin-icon-button admin-nav-toggle"
        aria-controls="admin-sidebar"
        :aria-expanded="mobile ? open : !collapsed"
        :aria-label="
          mobile
            ? open
              ? 'Close navigation'
              : 'Open navigation'
            : collapsed
              ? 'Expand navigation'
              : 'Collapse navigation'
        "
        @click="$emit('toggle')"
      >
        <AdminIcon name="menu" />
      </button>
      <div>
        <h1>{{ title }}</h1>
        <p>SLPA / Administrator workspace</p>
      </div>
    </div>
    <div class="admin-topbar-account">
      <NotificationBell role="admin" />
      <div class="admin-profile-chip" role="group" aria-label="Signed-in administrator">
        <span class="admin-avatar" aria-hidden="true">AD</span>
        <div class="admin-profile-copy">
          <strong>Administrator</strong>
          <span class="admin-account-name" :title="email || undefined">{{
            email || 'Administrator account'
          }}</span>
        </div>
      </div>
    </div>
  </header>
</template>
