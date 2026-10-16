import { computed, reactive, watch } from 'vue'
import {
  suggestSinhalaName,
  suggestSinhalaPosition,
  suggestSinhalaHonorific,
} from '../services/sinhalaSuggestions.js'

export function useSinhalaAutofill(form) {
  const edited = reactive({ full_name_si: false, designation_si: false, sinhala_honorific: false })
  const suggestions = computed(() => ({
    full_name_si: suggestSinhalaName(form.full_name),
    designation_si: suggestSinhalaPosition(form.designation),
    sinhala_honorific: suggestSinhalaHonorific(form.english_pronoun),
  }))
  for (const target of Object.keys(edited)) {
    watch(
      () => suggestions.value[target],
      (value) => {
        if (!edited[target]) form[target] = value
      },
      { immediate: true, flush: 'sync' },
    )
  }
  function markEdited(key) {
    if (Object.hasOwn(edited, key))
      edited[key] = Boolean(form[key] && form[key] !== suggestions.value[key])
  }
  function useSuggestion(key) {
    if (!Object.hasOwn(edited, key)) return
    edited[key] = false
    form[key] = suggestions.value[key]
  }
  return { edited, suggestions, markEdited, useSuggestion }
}
