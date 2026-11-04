import { test } from 'node:test'
import assert from 'node:assert/strict'
import { effectScope, reactive } from 'vue'
import { suggestSinhalaName, suggestSinhalaPosition } from '../src/services/sinhalaSuggestions.js'
import { useSinhalaAutofill } from '../src/composables/useSinhalaAutofill.js'

test('name suggestions preserve spacing, initials and existing Sinhala text', () => {
  assert.equal(suggestSinhalaName('Lahiru'), 'ලහිරු')
  assert.equal(suggestSinhalaName('Nimal Perera'), 'නිමල් පෙරේරා')
  assert.equal(suggestSinhalaName('Sunil'), 'සුනිල්')
  assert.equal(suggestSinhalaName('Isuru'), 'ඉසුරු')
  assert.equal(suggestSinhalaName('K. Nimal'), 'K. නිමල්')
  assert.equal(suggestSinhalaName('නිමල් Perera'), 'නිමල් පෙරේරා')
  assert.equal(suggestSinhalaName(''), '')
  assert.equal(suggestSinhalaName('Name123'), '')
  assert.equal(suggestSinhalaName('Xavier'), '')
})

test('known positions use translations and other manually typed titles receive phonetic Sinhala', () => {
  assert.equal(suggestSinhalaPosition('Driver'), 'රියදුරු')
  assert.equal(suggestSinhalaPosition('  DRIVER  '), 'රියදුරු')
  assert.equal(suggestSinhalaPosition('Computer   Operator'), 'පරිගණක ක්‍රියාකරු')
  assert.equal(suggestSinhalaPosition('Clerk'), 'ලිපිකරු')
  assert.equal(suggestSinhalaPosition('Welder'), 'වෙල්ඩෙර්')
  assert.equal(suggestSinhalaPosition('Senior Driver'), 'ජ්‍යෙෂ්ඨ රියදුරු')
  assert.equal(suggestSinhalaPosition('Manager'), 'කළමනාකරු')
  assert.equal(suggestSinhalaPosition('Assistant Manager'), 'සහකාර කළමනාකරු')
  assert.match(suggestSinhalaPosition('Welder (Grade 2)'), /\(.*2\)/u)
  assert.equal(suggestSinhalaPosition(''), '')
})

test('English typing fills Sinhala and clearing English clears only automatic values', () => {
  const scope = effectScope()
  try {
    const form = reactive({
      full_name: '',
      full_name_si: '',
      designation: '',
      designation_si: '',
      english_pronoun: '',
      sinhala_honorific: '',
    })
    scope.run(() => useSinhalaAutofill(form))
    form.full_name = 'Lahiru'
    form.designation = 'Driver'
    form.english_pronoun = 'he'
    assert.equal(form.full_name_si, 'ලහිරු')
    assert.equal(form.designation_si, 'රියදුරු')
    assert.equal(form.sinhala_honorific, 'මහතා')
    form.english_pronoun = 'she'
    assert.equal(form.sinhala_honorific, 'මහත්මිය')
    form.designation = 'Welder'
    assert.equal(form.designation_si, 'වෙල්ඩෙර්')
    form.designation = ''
    assert.equal(form.designation_si, '')
    form.full_name = ''
    assert.equal(form.full_name_si, '')
  } finally {
    scope.stop()
  }
})

test('manual Sinhala corrections survive English changes until suggestion is explicitly chosen', () => {
  const scope = effectScope()
  try {
    const form = reactive({
      full_name: '',
      full_name_si: '',
      designation: '',
      designation_si: '',
      english_pronoun: '',
      sinhala_honorific: '',
    })
    const autofill = scope.run(() => useSinhalaAutofill(form))
    form.full_name = 'Lahiru'
    form.full_name_si = 'නිල නම'
    autofill.markEdited('full_name_si')
    form.full_name = 'Nimal'
    assert.equal(form.full_name_si, 'නිල නම')
    assert.equal(autofill.suggestions.value.full_name_si, 'නිමල්')
    autofill.useSuggestion('full_name_si')
    assert.equal(form.full_name_si, 'නිමල්')
    form.full_name = 'Sunil'
    assert.equal(form.full_name_si, 'සුනිල්')
    form.designation = 'Driver'
    form.designation_si = 'නිල තනතුර'
    autofill.markEdited('designation_si')
    form.designation = 'Clerk'
    assert.equal(form.designation_si, 'නිල තනතුර')
    form.designation_si = ''
    autofill.markEdited('designation_si')
    form.designation = 'Manager'
    assert.equal(form.designation_si, 'කළමනාකරු')
    form.english_pronoun = 'he'
    form.sinhala_honorific = 'මහත්මිය'
    autofill.markEdited('sinhala_honorific')
    form.english_pronoun = ''
    assert.equal(form.sinhala_honorific, 'මහත්මිය')
    autofill.markEdited('username')
    assert.equal(Object.hasOwn(autofill.edited, 'username'), false)
  } finally {
    scope.stop()
  }
})
