<script setup>
import { onMounted, onBeforeUnmount, ref } from 'vue'
import { listEmployeeAccounts } from '@/services/employeeAccounts'
const total = ref(null),
  error = ref(''),
  loading = ref(false)
let timer,
  disposed = false
async function load() {
  if (loading.value) return
  loading.value = true
  try {
    const result = await listEmployeeAccounts({ per_page: 1 })
    if (!disposed) {
      total.value = result.meta.total
      error.value = ''
    }
  } catch {
    if (!disposed) error.value = 'Unable to load employee account approvals.'
  } finally {
    loading.value = false
  }
}
onMounted(() => {
  load()
  timer = setInterval(load, 30000)
  window.addEventListener('focus', load)
})
onBeforeUnmount(() => {
  disposed = true
  clearInterval(timer)
  window.removeEventListener('focus', load)
})
</script>
<template>
  <section class="account-alert admin-surface" :class="{ 'is-clear': total === 0 && !error }" aria-label="Employee account approvals">
    <div>
      <h2>
        {{ total === 0 && !error ? 'No employee accounts awaiting approval' : 'Employee account approvals' }} <span v-if="total !== null && total > 0">{{ total }}</span>
      </h2>
      <p v-if="error" role="alert">
        {{ error }}
        <button class="admin-text-link" type="button" :disabled="loading" @click="load">
          Retry
        </button>
      </p>
      <p v-else-if="total !== 0" role="status">
        {{
          total === null
            ? 'Checking registrations…'
            : total
              ? `${total} employee application${total === 1 ? '' : 's'} awaiting review.`
              : 'No employee accounts awaiting approval.'
        }}
      </p>
    </div>
    <RouterLink :class="total === 0 && !error ? 'admin-text-link' : 'admin-primary-button'" to="/admin/employees"
      >{{ total === 0 && !error ? 'View employee accounts' : 'Review employee accounts' }}</RouterLink
    >
  </section>
</template>
<style scoped>
.account-alert {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  padding: 18px 22px;
  margin: 0 0 24px;
  border-left: 3px solid #b38b3d;
  background: linear-gradient(100deg, #fffaf0, #fff 65%);
}
h2 {
  margin: 0 0 8px;
  font-size: 15px;
}
h2 span {
  display: inline-block;
  padding: 3px 9px;
  border-radius: 12px;
  background: #fff2d3;
  color: #735719;
  font-size: 12px;
}
p {
  margin: 0;
  color: #576981;
  font-size: 14px;
}
.account-alert.is-clear {
  border-left-color: #70a995;
  background: #f8fcfa;
}
.account-alert.is-clear > div { display: flex; align-items: center; gap: 12px; }
.account-alert.is-clear h2 { margin: 0; font-weight: 600; }
.account-alert.is-clear .admin-text-link { min-height: 36px; }
.is-clear h2 span { background: #e5f2eb; color: #28644b; }
</style>
