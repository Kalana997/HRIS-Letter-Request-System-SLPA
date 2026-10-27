<script setup>
import EmployeeLayout from '@/components/EmployeeLayout.vue'
import AdminIcon from '@/components/admin/AdminIcon.vue'
import StatCard from '@/components/admin/StatCard.vue'
import EmployeeRequestsTable from '@/components/EmployeeRequestsTable.vue'
import { useAuthStore } from '@/stores/auth'
import { useDashboardSummary } from '@/composables/useDashboardSummary'
const auth = useAuthStore()
const { summary, loading, error, load } = useDashboardSummary('employee')
const stats = [{label:'Pending',tone:'gold',icon:'pending',metric:'pending_requests'},{label:'Approved',tone:'green',icon:'approved',metric:'approved_requests'},{label:'Rejected',tone:'red',icon:'rejected',metric:'rejected_requests'},{label:'Total Requests',tone:'cyan',icon:'document',metric:'total_requests'}]
</script>
<template>
  <EmployeeLayout title="Employee Dashboard" subtitle="SLPA / Employee workspace">
    <section class="admin-welcome"><div><p class="admin-eyebrow">EMPLOYEE WORKSPACE</p><h2>Welcome back, {{ auth.user?.employee?.full_name || auth.user?.employee?.emp_no || 'Employee' }}</h2><p>Manage your official letter requests and track their progress.</p></div><RouterLink class="admin-primary-button" to="/employee/requests/new">Request New Letter <AdminIcon name="arrow" /></RouterLink></section>
    <div class="admin-stat-grid"><StatCard v-for="stat in stats" :key="stat.label" :label="stat.label" :icon="stat.icon" :tone="stat.tone" :value="summary?.counts[stat.metric] ?? null" :loading="loading" /></div>
    <p v-if="error" class="dashboard-error" role="alert">Unable to load dashboard data. {{ error }} <button class="admin-text-link" type="button" :disabled="loading" @click="load">Retry</button></p><section class="admin-surface admin-request-section" aria-labelledby="employee-recent-title"><div class="admin-section-heading"><div><h2 id="employee-recent-title">My Recent Requests</h2><p>Track your submitted letter requests</p></div><RouterLink class="admin-text-link" to="/employee/requests">My Requests <AdminIcon name="arrow" /></RouterLink></div><EmployeeRequestsTable recent :rows="summary?.recent_requests ?? []" :summary-loading="loading" :summary-error="error" @retry="load" /></section>
  </EmployeeLayout>
</template>
