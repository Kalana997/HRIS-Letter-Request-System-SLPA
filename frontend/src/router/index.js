import { createRouter, createWebHistory } from 'vue-router'
import { useAuthStore, dashboardFor } from '@/stores/auth'

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes: [
    {
      path: '/',
      name: 'access',
      component: () => import('@/views/AccessSelectionView.vue'),
      meta: { publicAuth: true },
    },
    { path: '/login', redirect: '/' },
    {
      path: '/admin/forgot-password',
      name: 'admin-forgot-password',
      component: () => import('@/views/PasswordRecoveryView.vue'),
      props: { reset: false },
      meta: { credentialRecovery: true },
    },
    {
      path: '/admin/reset-password',
      name: 'admin-reset-password',
      component: () => import('@/views/PasswordRecoveryView.vue'),
      props: { reset: true },
      meta: { credentialRecovery: true },
    },
    {
      path: '/employee/forgot-password',
      name: 'employee-forgot-password',
      component: () => import('@/views/PasswordRecoveryView.vue'),
      props: { reset: false, portal: 'employee' },
      meta: { credentialRecovery: true },
    },
    {
      path: '/employee/reset-password',
      name: 'employee-reset-password',
      component: () => import('@/views/PasswordRecoveryView.vue'),
      props: { reset: true, portal: 'employee' },
      meta: { credentialRecovery: true },
    },
    {
      path: '/verify-email',
      name: 'verify-email',
      component: () => import('@/views/EmailVerificationView.vue'),
    },
    {
      path: '/employee/application',
      name: 'employee-application',
      component: () => import('@/views/EmployeeRegistrationView.vue'),
      props: { applicationMode: true },
      meta: { publicAuth: true },
    },
    {
      path: '/employee/register',
      name: 'employee-register',
      component: () => import('@/views/EmployeeRegistrationView.vue'),
      meta: { publicAuth: true },
    },
    {
      path: '/employee/login',
      name: 'employee-login',
      component: () => import('@/views/LoginView.vue'),
      props: { portal: 'employee' },
      meta: { publicAuth: true },
    },
    {
      path: '/admin/login',
      name: 'admin-login',
      component: () => import('@/views/LoginView.vue'),
      props: { portal: 'admin' },
      meta: { publicAuth: true },
    },
    {
      path: '/employee/dashboard',
      name: 'employee',
      component: () => import('@/views/EmployeeDashboard.vue'),
      meta: { role: 'employee' },
    },
    {
      path: '/employee/requests/new',
      name: 'employee-request-new',
      component: () => import('@/views/EmployeeNewRequestView.vue'),
      meta: { role: 'employee' },
    },
    ...[
      {
        path: 'requests',
        title: 'My Requests',
        description: 'Track your submitted letter requests.',
      },
      {
        path: 'notifications',
        title: 'Notifications',
        description: 'Updates about your official letter requests.',
      },
    ].map(({ path, ...props }) => ({
      path: `/employee/${path}`,
      name: `employee-${path}`,
      component: () => import('@/views/EmployeeSectionView.vue'),
      props,
      meta: { role: 'employee' },
    })),
    {
      path: '/admin/dashboard',
      name: 'admin',
      component: () => import('@/views/AdminDashboard.vue'),
      meta: { role: 'admin' },
    },
    { path: '/employee', redirect: '/employee/dashboard' },
    {
      path: '/admin/requests',
      name: 'admin-requests',
      component: () => import('@/views/AdminRequestsView.vue'),
      meta: { role: 'admin' },
    },
    {
      path: '/admin/requests/:id',
      name: 'admin-request-detail',
      component: () => import('@/views/AdminRequestDetailView.vue'),
      meta: { role: 'admin' },
    },
    {
      path: '/admin/employees',
      name: 'admin-employees',
      component: () => import('@/views/AdminEmployeeAccountsView.vue'),
      meta: { role: 'admin' },
    },
    {
      path: '/admin/templates',
      name: 'admin-templates',
      component: () => import('@/views/AdminTemplatesView.vue'),
      meta: { role: 'admin' },
    },
    ...[
      {
        path: 'notifications',
        title: 'Notifications',
        icon: 'notifications',
        description: 'View updates about letter requests and administrator activity.',
      },
    ].map(({ path, ...props }) => ({
      path: `/admin/${path}`,
      name: `admin-${path}`,
      component: () => import('@/views/AdminSectionView.vue'),
      props,
      meta: { role: 'admin' },
    })),
    {
      path: '/admin/audit-logs',
      name: 'admin-audit-logs',
      component: () => import('@/views/AdminAuditLogsView.vue'),
      meta: { role: 'admin' },
    },
    { path: '/admin', redirect: '/admin/dashboard' },
    { path: '/:pathMatch(.*)*', redirect: '/' },
  ],
})

router.beforeEach(async (to) => {
  const auth = useAuthStore()
  if (to.meta.credentialRecovery) return
  if (auth.token) await auth.verifySession()
  if (auth.token && !auth.isAuthenticated) return false
  if (to.meta.role && !auth.isAuthenticated) return { name: `${to.meta.role}-login` }
  if (
    auth.isAuthenticated &&
    (to.meta.publicAuth || (to.meta.role && to.meta.role !== auth.user.role))
  )
    return { name: dashboardFor(auth.user.role) }
})
export default router
