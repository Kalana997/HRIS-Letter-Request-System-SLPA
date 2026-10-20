<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { downloadEmployeeFinalPdf } from '@/services/employeeLetterRequests'
import { downloadAdminFinalPdf } from '@/services/letterRequests'
import { finalDocuments, pdfFilename } from '@/services/letterDocuments'
import AdminIcon from '@/components/admin/AdminIcon.vue'

const props = defineProps({
  requestId: { type: String, required: true },
  trackingId: { type: String, required: true },
  documents: { type: Array, default: () => [] },
  actor: {
    type: String,
    required: true,
    validator: (value) => ['employee', 'admin'].includes(value),
  },
})
const available = computed(() => finalDocuments(props.documents))
const busy = ref(''),
  action = ref(''),
  error = ref('')
let sequence = 0
const urls = new Set(),
  timers = new Set(),
  intervals = new Set(),
  pendingTabs = new Set()
function release(url) {
  URL.revokeObjectURL(url)
  urls.delete(url)
}
function cleanup() {
  ++sequence
  timers.forEach(clearTimeout)
  timers.clear()
  intervals.forEach(clearInterval)
  intervals.clear()
  urls.forEach((url) => URL.revokeObjectURL(url))
  urls.clear()
  pendingTabs.forEach((tab) => tab.close())
  pendingTabs.clear()
  busy.value = ''
  error.value = ''
}
watch(() => [props.requestId, props.documents, props.actor], cleanup)
onBeforeUnmount(cleanup)

async function access(item, kind) {
  if (busy.value || !available.value.some((document) => document.id === item.id)) return
  const current = sequence
  busy.value = item.id
  action.value = kind
  error.value = ''
  let tab, url
  try {
    if (kind === 'view') {
      tab = window.open('about:blank', '_blank')
      if (!tab) {
        error.value = 'Allow pop-ups to view the PDF, or use Download PDF.'
        return
      }
      tab.opener = null
      pendingTabs.add(tab)
      tab.document.title = 'Opening final PDF'
      tab.document.body.textContent = 'Retrieving your final PDF securely...'
    }
    const retrieve = props.actor === 'admin' ? downloadAdminFinalPdf : downloadEmployeeFinalPdf
    const blob = await retrieve(props.requestId, item.id)
    if (current !== sequence) {
      tab?.close()
      return
    }
    if (tab?.closed) return
    url = URL.createObjectURL(blob)
    urls.add(url)
    if (kind === 'view') {
      tab.location.replace(url)
      pendingTabs.delete(tab)
      const timer = setInterval(() => {
        if (tab.closed) {
          release(url)
          clearInterval(timer)
          intervals.delete(timer)
        }
      }, 1000)
      intervals.add(timer)
    } else {
      const link = document.createElement('a')
      link.href = url
      link.download = pdfFilename(props.trackingId, item.template_code)
      document.body.appendChild(link)
      link.click()
      link.remove()
      const timer = setTimeout(() => {
        release(url)
        timers.delete(timer)
      }, 60000)
      timers.add(timer)
    }
  } catch (failure) {
    tab?.close()
    if (url) release(url)
    if (current !== sequence) return
    const messages = {
      401: 'Your session has expired. Please sign in again.',
      403: 'You do not have permission to access this PDF.',
      404: 'This final PDF is no longer available. Refresh the request and try again.',
      0: 'Unable to retrieve the PDF. Check your connection and try again.',
    }
    error.value =
      messages[failure?.status] || 'Unable to retrieve the final PDF. Please try again later.'
  } finally {
    if (tab) pendingTabs.delete(tab)
    if (current === sequence) busy.value = ''
  }
}
</script>

<template>
  <section
    v-if="available.length"
    class="final-documents"
    :class="{ 'employee-documents': actor === 'employee' }"
    aria-label="Final Documents"
    :aria-busy="Boolean(busy)"
  >
    <article v-for="item in available" :key="item.id" class="final-document">
      <h3>{{ item.template_name }}</h3>
      <p v-if="actor === 'admin'" class="document-note">{{ item.template_code }} · PDF available</p>
      <div class="document-actions">
        <button class="view-button" type="button" :disabled="Boolean(busy)" @click="access(item, 'view')">
          <AdminIcon name="document" />{{
            busy === item.id && action === 'view' ? 'Opening PDF...' : 'View PDF'
          }}
        </button>
        <button class="download-button" type="button" :disabled="Boolean(busy)" @click="access(item, 'download')">
          <AdminIcon name="download" />{{
            busy === item.id && action === 'download' ? 'Downloading...' : 'Download PDF'
          }}
        </button>
      </div>
    </article>
    <p v-if="error" class="document-error" role="alert">{{ error }}</p>
  </section>
</template>

<style scoped>
.final-documents {
  display: grid;
  gap: 16px;
}
.documents-title {
  margin: 0;
  font-size: 14px;
  font-weight: 700;
}
.final-document {
  padding: 14px;
  border: 1px solid #bfd0dc;
  border-radius: 12px;
  background: #f3f7fa;
}
.final-document h3 {
  margin: 0 0 8px;
  font-size: 14px;
}
.document-note {
  font-size: 13px;
  color: var(--text-secondary);
  overflow-wrap: anywhere;
  white-space: normal;
}
.document-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.document-actions button {
  padding: 9px 12px;
  border: 1px solid #bfd0dc;
  border-radius: 10px;
  background: white;
  color: var(--blue-600);
  font-size: 12px;
  font-weight: 600;
}
.document-actions button:disabled {
  cursor: wait;
  opacity: 0.65;
}
.document-actions button { display: inline-flex; align-items: center; justify-content: center; gap: 6px; cursor: pointer; }
.document-actions button svg { width: 16px; height: 16px; flex-shrink: 0; }
.document-actions .view-button { color: #245477; background: #f7fafc; border-color: #90a8bd; }
.document-actions .download-button { color: white; background: #245c89; border-color: #245c89; }
.document-actions .view-button:hover:not(:disabled) { background: #e1ebf3; }
.document-actions .download-button:hover:not(:disabled) { background: #19476d; }
.document-actions button:focus-visible { outline: 3px solid #0a75b9; outline-offset: 3px; }
.employee-documents { gap: 8px; min-width: 460px; }
.employee-documents .final-document { display: grid; grid-template-columns: minmax(155px, 1fr) auto; align-items: center; gap: 12px; padding: 0 0 8px; border: 0; border-bottom: 1px solid #dbe5ed; border-radius: 0; background: transparent; }
.employee-documents .final-document:last-of-type { padding-bottom: 0; border-bottom: 0; }
.employee-documents .final-document h3 { margin: 0; font-size: 13px; white-space: normal; }
.employee-documents .document-actions { flex-wrap: nowrap; gap: 6px; }
.employee-documents .document-actions button { flex: 0 0 auto; min-height: 36px; padding: 7px 10px; font-size: 12px; white-space: nowrap; }
.document-error {
  color: #a43f52;
  font-size: 13px;
  white-space: normal;
}
</style>
