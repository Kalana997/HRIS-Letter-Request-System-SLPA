<script setup>
import AdminLayout from '@/components/admin/AdminLayout.vue'
import AdminIcon from '@/components/admin/AdminIcon.vue'
import NotificationsList from '@/components/NotificationsList.vue'
defineProps({ title: String, icon: String, description: String })
</script>
<template>
  <AdminLayout :title="title" :class="{ 'admin-notifications-page': title === 'Notifications' }"
    ><section class="admin-section-intro">
      <p class="admin-eyebrow">ADMINISTRATOR WORKSPACE</p>
      <h2>{{ title }}</h2>
      <p>{{ description }}</p>
    </section>
    <section v-if="title === 'Notifications'" class="admin-surface notifications-surface">
      <NotificationsList role="admin" />
    </section>
    <section v-else class="admin-surface admin-section-empty">
      <span class="admin-empty-icon"><AdminIcon :name="icon" /></span>
      <h3>{{ title }} workspace</h3>
      <p>This section is not connected to a data service yet.</p>
      <p>Records and management tools will be available when the service is connected.</p>
      <RouterLink class="admin-primary-button" to="/admin/dashboard"
        >Return to dashboard <AdminIcon name="arrow"
      /></RouterLink></section
  ></AdminLayout>
</template>

<style scoped>
:global(#app .admin-notifications-page) {
  --page-background: #f4f8fc;
}
.notifications-surface {
  border: 1px solid #d9e2ec;
  border-radius: 15px;
  box-shadow: 0 4px 14px rgba(15, 23, 42, 0.035);
  background: #fff;
}
</style>
