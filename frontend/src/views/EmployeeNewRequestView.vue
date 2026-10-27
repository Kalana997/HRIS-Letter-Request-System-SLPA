<script setup>
import EmployeeLayout from '@/components/EmployeeLayout.vue'
import EmployeeRequestForm from '@/components/EmployeeRequestForm.vue'
import { ref, onMounted, onBeforeUnmount } from 'vue'
import { getEmployeeLetterTypes } from '@/services/employeeLetterRequests'
const letterTypes = ref([]), loading = ref(true), error = ref('')
let sequence = 0
async function loadLetterTypes() {
  const current = ++sequence
  loading.value = true
  error.value = ''
  letterTypes.value = []
  try {
    const records = await getEmployeeLetterTypes()
    if (current === sequence) letterTypes.value = records
  } catch (failure) {
    if (current === sequence) error.value = failure instanceof Error ? failure.message : 'Please try again.'
  } finally {
    if (current === sequence) loading.value = false
  }
}
onMounted(loadLetterTypes)
onBeforeUnmount(() => { ++sequence })
</script>
<template>
  <EmployeeLayout title="Request New Letter" subtitle="Select one or more official letter types and provide the required information."><section class="admin-section-intro"><p class="admin-eyebrow">EMPLOYEE WORKSPACE</p><h2>Request New Letter</h2><p>Select one or more official letter types and provide the required information.</p></section><EmployeeRequestForm :letter-types="letterTypes" :loading="loading" :error="error" @retry="loadLetterTypes" /></EmployeeLayout>
</template>
