<script setup>
import EmployeeLayout from '@/components/EmployeeLayout.vue'
import EmployeeRequestsTable from '@/components/EmployeeRequestsTable.vue'
import NotificationsList from '@/components/NotificationsList.vue'
defineProps({ title: String, description: String })
</script>
<template>
  <EmployeeLayout :title="title" :subtitle="description"><section class="admin-section-intro"><p class="admin-eyebrow">EMPLOYEE WORKSPACE</p><h2>{{ title }}</h2><p>{{ description }}</p></section><section class="admin-surface admin-request-section"><EmployeeRequestsTable v-if="title === 'My Requests'" /><NotificationsList v-else-if="title === 'Notifications'" role="employee" /></section></EmployeeLayout>
</template>
