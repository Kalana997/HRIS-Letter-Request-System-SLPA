<script setup>
import AdminLayout from '@/components/admin/AdminLayout.vue'
import AdminIcon from '@/components/admin/AdminIcon.vue'
import StatCard from '@/components/admin/StatCard.vue'
import RequestTable from '@/components/admin/RequestTable.vue'
import QuickActions from '@/components/admin/QuickActions.vue'
import PendingEmployeeAccounts from '@/components/admin/PendingEmployeeAccounts.vue'
import NotificationsList from '@/components/NotificationsList.vue'
import { useDashboardSummary } from '@/composables/useDashboardSummary'
const { summary, loading, error, load } = useDashboardSummary('admin')
const stats = [
  { label: 'Pending Requests', icon: 'pending', tone: 'gold', metric: 'pending_requests' },
  { label: 'Approved', icon: 'approved', tone: 'green', metric: 'approved_requests' },
  { label: 'Rejected', icon: 'rejected', tone: 'red', metric: 'rejected_requests' },
  { label: 'Active Templates', icon: 'templates', tone: 'cyan', metric: 'active_templates' },
]
</script>
<template>
  <AdminLayout class="compact-admin"
    ><section class="admin-welcome">
      <div>
        <p class="admin-eyebrow">ADMINISTRATOR WORKSPACE</p>
        <h2>Welcome back, Administrator</h2>
        <p>Manage employee letter requests, approvals, templates and system activity.</p>
      </div>
      <RouterLink class="admin-primary-button" to="/admin/requests"
        >{{ summary?.counts.pending_requests > 0 ? 'Review Requests' : 'View All Requests' }}
        <AdminIcon name="arrow"
      /></RouterLink>
    </section>
    <PendingEmployeeAccounts />
    <div class="admin-stat-grid">
      <StatCard
        v-for="stat in stats"
        :key="stat.label"
        :label="stat.label"
        :icon="stat.icon"
        :tone="stat.tone"
        :value="summary?.counts[stat.metric] ?? null"
        :loading="loading"
      />
    </div>
    <p v-if="error" class="dashboard-error" role="alert">
      Unable to load dashboard data. {{ error }}
      <button class="admin-text-link" type="button" :disabled="loading" @click="load">Retry</button>
    </p>
    <div class="admin-overview-grid">
      <div class="dashboard-primary">
        <RequestTable
          :requests="summary?.recent_requests ?? []"
          :loading="loading"
          :error="error"
          @retry="load"
        />
        <QuickActions />
      </div>
      <section
        class="admin-surface dashboard-notifications"
        aria-labelledby="dashboard-notifications-title"
      >
        <header class="admin-section-heading dashboard-notifications-heading">
          <div>
            <h2 id="dashboard-notifications-title">Recent notifications</h2>
            <p>Recent account and letter activity</p>
          </div>
          <RouterLink class="admin-text-link" to="/admin/notifications"
            >View all <AdminIcon name="arrow"
          /></RouterLink>
        </header>
        <NotificationsList role="admin" compact />
      </section></div
  ></AdminLayout>
</template>
<style scoped>
:global(#app .compact-admin) {
  --page-background: #f4f8fc;
  --text-primary: #102a43;
  --border: #d9e2ec;
  --card-radius: 15px;
  --card-shadow: 0 3px 14px rgba(15, 53, 84, 0.04);
}
.compact-admin :deep(.admin-section-heading h2),
.compact-admin :deep(.admin-quick-heading h2) {
  font-weight: 700;
  line-height: 1.4;
}
.compact-admin :deep(.admin-stat-icon) {
  width: 36px;
  height: 36px;
  flex-shrink: 0;
}
.compact-admin :deep(.admin-stat-icon svg) {
  width: 20px;
  height: 20px;
}
.compact-admin :deep(.admin-request-table th) {
  color: #334e68;
  background: #edf3f8;
  font-weight: 600;
}
.compact-admin :deep(.admin-request-table td) {
  line-height: 1.6;
  vertical-align: middle;
}
.compact-admin :deep(.request-submitted) {
  white-space: nowrap;
  font-variant-numeric: tabular-nums;
  color: #486078;
}
.compact-admin :deep(.request-status) {
  padding: 4px 9px;
  line-height: 1.4;
  font-weight: 600;
}
.compact-admin :deep(.admin-request-section .admin-view-request) {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-height: 34px;
  padding: 6px 10px;
  border: 1px solid #bfdbfe;
  background: #eff6ff;
  color: #075985;
  white-space: nowrap;
  transition:
    background 180ms ease,
    border-color 180ms ease,
    transform 180ms ease,
    box-shadow 180ms ease;
}
.compact-admin :deep(.admin-request-section .admin-view-request:hover) {
  background: #e0efff;
  border-color: #93bde7;
  transform: translateY(-1px);
  box-shadow: 0 3px 8px rgba(15, 53, 84, 0.06);
}
.compact-admin :deep(.admin-action-tile) {
  border-color: #d9e2ec;
  cursor: pointer;
  min-height: 84px;
}
.compact-admin :deep(.admin-action-tile:hover),
.compact-admin :deep(.admin-action-tile:focus-visible) {
  transform: translateY(-2px);
  box-shadow: 0 8px 20px rgba(15, 23, 42, 0.06);
}
.compact-admin :deep(.admin-action-icon) {
  background: #eaf6fc;
  width: 36px;
  height: 36px;
}
.compact-admin :deep(.admin-action-arrow) {
  flex-shrink: 0;
  margin-right: 0;
}
.compact-admin :deep(.dashboard-notifications .notifications-list.is-compact) {
  padding: 20px;
}
.compact-admin :deep(.dashboard-notifications .admin-empty) {
  min-height: 166px;
  padding: 18px 8px;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
}
.compact-admin :deep(.dashboard-notifications .admin-empty-icon) {
  width: 44px;
  height: 44px;
  background: #eaf6fc;
  color: #146f99;
  margin-bottom: 12px;
}
.compact-admin :deep(.dashboard-notifications .admin-empty-icon svg) {
  width: 22px;
  height: 22px;
}
.compact-admin :deep(.dashboard-notifications .admin-empty p) {
  max-width: 30ch;
  margin: 6px 0 0;
}
.compact-admin :deep(.admin-content) {
  padding-top: 20px;
}
.compact-admin :deep(.admin-welcome) {
  margin-bottom: 18px;
}
:global(#app .compact-admin .admin-welcome h2) {
  font-size: clamp(30px, 2.4vw, 32px);
  font-weight: 700;
}
.compact-admin :deep(.admin-welcome p:not(.admin-eyebrow)) {
  margin-top: 5px;
  font-size: 14px;
}
.compact-admin :deep(.account-alert) {
  padding: 13px 18px;
  margin-bottom: 18px;
  gap: 12px;
}
.compact-admin :deep(.account-alert h2) {
  margin-bottom: 4px;
  font-size: 14px;
}
.compact-admin :deep(.account-alert p) {
  font-size: 13px;
}
:global(#app .compact-admin .admin-stat-grid) {
  gap: 18px;
  margin-bottom: 22px;
}
:global(#app .compact-admin .admin-stat) {
  min-height: 126px;
  padding: 20px;
}
.compact-admin :deep(.admin-stat-heading) {
  font-size: 13px;
}
:global(#app .compact-admin .admin-stat > strong) {
  margin-top: 10px;
  font-size: 32px;
  font-weight: 700;
}
.compact-admin :deep(.admin-stat small) {
  display: none;
}
.compact-admin :deep(.admin-overview-grid) {
  gap: 22px;
  align-items: start;
  grid-template-columns: minmax(0, 1.6fr) minmax(300px, 1fr);
}
.dashboard-primary {
  align-content: start;
  display: grid;
  gap: 22px;
  min-width: 0;
}
.dashboard-notifications {
  min-width: 0;
}
.dashboard-notifications-heading {
  padding: 16px 18px;
  min-height: 68px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
  border-bottom: 1px solid var(--border-soft);
}
.dashboard-notifications-heading h2 {
  font-size: 18px;
  margin: 0 0 5px;
  letter-spacing: -0.02em;
}
.dashboard-notifications-heading p {
  margin: 0;
  font-size: 12px;
  color: var(--text-secondary);
}
.dashboard-notifications-heading a {
  font-size: 12px;
}
.compact-admin :deep(.admin-request-section .admin-section-heading),
.compact-admin :deep(.admin-quick-heading) {
  padding: 16px 18px;
  min-height: 64px;
}
.compact-admin :deep(.admin-quick-heading p) {
  display: none;
}
.compact-admin :deep(.admin-quick-body) {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px;
  padding: 12px;
}
.compact-admin :deep(.admin-action-tile) {
  padding: 14px;
  gap: 12px;
}
.compact-admin :deep(.admin-action-tile strong) {
  font-size: 14px;
}
.compact-admin :deep(.admin-action-tile small) {
  font-size: 12px;
}
.compact-admin :deep(.admin-request-section .admin-empty) {
  padding: 22px 20px;
}
.compact-admin :deep(.admin-empty-icon) {
  width: 34px;
  height: 34px;
  margin-bottom: 12px;
}
@media (max-width: 1150px) {
  .compact-admin :deep(.admin-overview-grid) {
    grid-template-columns: 1fr;
  }
}
@media (max-width: 640px) {
  .compact-admin :deep(.admin-quick-body) {
    grid-template-columns: 1fr;
  }
  :global(#app .compact-admin .admin-stat) {
    min-height: 126px;
    padding: 18px;
  }
}
</style>
