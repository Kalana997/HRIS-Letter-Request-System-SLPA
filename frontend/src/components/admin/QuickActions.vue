<script setup>
import AdminIcon from './AdminIcon.vue'
const actions = [
  {
    title: 'Review Requests',
    detail: 'Open the letter request queue',
    path: '/admin/requests',
    icon: 'document',
  },
  {
    title: 'Manage Templates',
    detail: 'Organize official letter formats',
    path: '/admin/templates',
    icon: 'templates',
  },
  {
    title: 'Review Employee Accounts',
    detail: 'Approve or reject employee registrations',
    path: '/admin/employees',
    icon: 'employees',
  },
  {
    title: 'View Audit Logs',
    detail: 'Review system activity',
    path: '/admin/audit-logs',
    icon: 'audit',
  },
]
</script>
<template>
  <section class="admin-surface admin-quick-actions" aria-labelledby="quick-actions-title">
    <div class="admin-quick-heading">
      <h2 id="quick-actions-title">Quick Actions</h2>
      <p>Frequently used administrator tools</p>
    </div>
    <div class="admin-quick-body">
      <RouterLink
        v-for="action in actions"
        :key="action.path"
        :to="action.path"
        class="admin-action-tile"
        ><span class="admin-action-icon"><AdminIcon :name="action.icon" /></span
        ><span
          ><strong>{{ action.title }}</strong
          ><small>{{ action.detail }}</small></span
        ><AdminIcon class="admin-action-arrow" name="arrow"
      /></RouterLink>
    </div>
  </section>
</template>
