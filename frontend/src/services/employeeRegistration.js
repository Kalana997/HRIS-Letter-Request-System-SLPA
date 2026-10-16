import { apiRequest } from './api.js'

export const registrationSections = [
  {
    title: 'Personal details',
    fields: [
      {
        key: 'full_name',
        label: 'Full name in English',
        max: 255,
        autocomplete: 'name',
        placeholder: 'Example: Nimna Devindi',
        help: 'Use English letters only. Start each name with a capital letter.',
      },
      {
        key: 'full_name_si',
        label: 'Full name in Sinhala',
        max: 255,
        lang: 'si',
        help: 'Auto-filled. Check spelling.',
      },
      {
        key: 'gender',
        label: 'Gender',
        help: 'Select once. Your approved selection fills the wording in your letters automatically.',
        options: [
          ['male', 'Male'],
          ['female', 'Female'],
        ],
      },
    ],
  },
  {
    title: 'Employment details',
    fields: [
      {
        key: 'employee_category',
        label: 'Employee category',
        options: [
          ['labor', 'Labor'],
          ['non-labor', 'Non-labor'],
          ['executive', 'Executive'],
        ],
      },
      { key: 'service_no', label: 'Service number', max: 20, help: 'Example: G16-75' },
      {
        key: 'designation',
        label: 'Position in English',
        max: 255,
        placeholder: 'Example: Senior Manager',
      },
      {
        key: 'designation_si',
        label: 'Position in Sinhala',
        max: 255,
        lang: 'si',
        help: 'Suggested Sinhala. Check the title.',
      },
      { key: 'appointment_date', label: 'Appointment date', type: 'date' },
      { key: 'retirement_date', label: 'Retirement date', type: 'date' },
      {
        key: 'executive_grade',
        label: 'Executive grade',
        max: 1,
        executiveOnly: true,
        placeholder: 'Example: A',
        help: 'Enter one capital English letter.',
      },
      {
        key: 'emp_no',
        label: 'Employee number',
        max: 6,
        help: '5–6 characters. Start with a capital English letter; use letters and digits only.',
        placeholder: 'Example: C12345',
      },
    ],
  },
  {
    title: 'Letter preference',
    fields: [
      {
        key: 'requested_letter_variant',
        label: 'Requested letter variant',
        options: [
          ['Age55', 'Age 55 letter'],
          ['Age60', 'Age 60 letter'],
          ['Probation', 'Probation letter'],
        ],
        help: 'This is the letter version you need, not your employee category or a calculated age. An administrator confirms eligibility.',
      },
      {
        key: 'preferred_letter_language',
        label: 'Letter language',
        options: [
          ['English', 'English'],
          ['Sinhala', 'Sinhala'],
          ['Both', 'English and Sinhala'],
        ],
        help: 'Your category, letter variant and language suggest the matching template for administrator review.',
      },
    ],
  },
  {
    title: 'Login details',
    fields: [
      { key: 'email', label: 'Email address', type: 'email', max: 254, autocomplete: 'email' },
      {
        key: 'password',
        label: 'SLPA Login Password',
        type: 'password',
        max: 128,
        autocomplete: 'new-password',
        help: 'Use at least 12 characters. Choose an SLPA Login Password, not your Gmail password or a Google App Password.',
      },
      {
        key: 'password_confirmation',
        label: 'Confirm SLPA Login Password',
        type: 'password',
        max: 128,
        autocomplete: 'new-password',
      },
    ],
  },
]

export function localToday() {
  const now = new Date()
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`
}

export const duplicateEmailMessage =
  'An account or application already exists with this email address.'

export function normalizeEnglishWords(
  value,
  { preserveAbbreviations = false, typing = false } = {},
) {
  const spaced = typing ? value : value.trim().replace(/[ \t]+/g, ' ')
  return spaced.replace(/[A-Za-z]+(?:'[A-Za-z]+)*/g, (word) => {
    if (preserveAbbreviations && word.toUpperCase() === 'HR') return 'HR'
    return word[0].toUpperCase() + word.slice(1).toLowerCase()
  })
}

export function normalizeEmployeeNumber(value) {
  return value.trim().replace(/[a-z]/g, (letter) => letter.toUpperCase())
}

export function normalizeRegistrationField(key, value) {
  if (typeof value !== 'string') return ''
  if (key === 'email') return value.trim().toLowerCase()
  if (key === 'service_no') return value.trim().replace(/[a-z]/g, (letter) => letter.toUpperCase())
  if (key === 'full_name') return normalizeEnglishWords(value)
  if (key === 'designation') return normalizeEnglishWords(value, { preserveAbbreviations: true })
  if (key === 'executive_grade') return value.replace(/[a-z]/g, (letter) => letter.toUpperCase())
  if (['full_name_si', 'designation_si'].includes(key)) return value.trim().replace(/[ \t]+/g, ' ')
  if (key === 'emp_no') return normalizeEmployeeNumber(value)
  return value
}

export function normalizeRegistration(form) {
  const normalized = Object.fromEntries(
    Object.entries(form).map(([key, value]) => [key, normalizeRegistrationField(key, value)]),
  )
  if (normalized.employee_category !== 'executive') normalized.executive_grade = ''
  return normalized
}

const serviceNumberPattern = /^[A-Z][A-Z0-9]*(?:-[A-Z0-9]+)*$/
const englishTitlePattern = /^[A-Za-z '\-&/().,]+$/
const englishNamePattern = /^[A-Z][a-z]*(?: [A-Z][a-z]*)*$/
const sinhalaTitlePattern = /^[\p{Script=Sinhala}\u200C\u200D '\-/(),.]+$/u
const sinhalaNamePattern = /^[\p{Script=Sinhala}\u200C\u200D '\u2019.\-]+$/u
const hasLetter = /\p{L}/u
const hasNumber = /\p{N}/u
const emailPattern =
  /^[A-Za-z0-9.!#$%&'*+/=?^_`{|}~-]+@[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)+$/

function validDate(value) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(value) || value.startsWith('0000-')) return false
  const date = new Date(`${value}T00:00:00Z`)
  return Number.isFinite(date.getTime()) && date.toISOString().slice(0, 10) === value
}

export function validateRegistration(source, photo, today = localToday()) {
  const form = normalizeRegistration(source)
  const errors = {}
  for (const field of registrationSections.flatMap((section) => section.fields)) {
    if (field.executiveOnly && form.employee_category !== 'executive') continue
    const value = form[field.key] || ''
    if (!field.optional && !value.trim()) errors[field.key] = `${field.label} is required.`
    else if (field.max && [...value].length > field.max)
      errors[field.key] = `Use no more than ${field.max} characters.`
    else if (field.options && !field.options.some(([key]) => key === value))
      errors[field.key] = 'Select a valid option.'
  }
  if (!form.gender) errors.gender = 'Please select Male or Female.'
  if (form.emp_no && !/^[A-Z][A-Z0-9]{4,5}$/.test(form.emp_no))
    errors.emp_no =
      'Employee number must be 5–6 characters, start with a capital English letter, and contain only letters and digits.'
  if (
    form.employee_category === 'executive' &&
    form.executive_grade &&
    !/^[A-Z]$/.test(form.executive_grade)
  )
    errors.executive_grade = 'Executive grade must be a single capital English letter.'
  if (
    form.service_no &&
    (form.service_no.length < 2 ||
      form.service_no.length > 20 ||
      !serviceNumberPattern.test(form.service_no))
  )
    errors.service_no =
      'Service number must start with a capital English letter and contain only letters, numbers and hyphens.'
  if (
    form.designation &&
    (!englishTitlePattern.test(form.designation) || !/[A-Za-z]/.test(form.designation))
  )
    errors.designation =
      'Position in English must contain valid English words and each word must start with a capital letter.'
  if (
    form.designation_si &&
    (!sinhalaTitlePattern.test(form.designation_si) ||
      !hasLetter.test(form.designation_si) ||
      hasNumber.test(form.designation_si))
  )
    errors.designation_si = 'Position in Sinhala must contain Sinhala characters only.'
  if (form.full_name && !englishNamePattern.test(form.full_name))
    errors.full_name =
      'Each name must start with a capital letter and contain English letters only.'
  if (
    form.full_name_si &&
    (!sinhalaNamePattern.test(form.full_name_si) ||
      !hasLetter.test(form.full_name_si) ||
      hasNumber.test(form.full_name_si))
  )
    errors.full_name_si =
      'Full name in Sinhala must contain Sinhala characters and name punctuation only.'
  if (
    form.email &&
    (form.email.length > 254 ||
      !emailPattern.test(form.email) ||
      /(^\.|\.$|\.\.)/.test(form.email.split('@')[0]) ||
      form.email.split('@')[0].length > 64)
  )
    errors.email = 'Enter a valid email address.'
  if (form.password && [...form.password].length < 12)
    errors.password = 'Use at least 12 characters.'
  if (form.password_confirmation && form.password_confirmation !== form.password)
    errors.password_confirmation = 'Passwords must match.'
  for (const key of ['appointment_date', 'retirement_date']) {
    if (form[key] && !validDate(form[key])) errors[key] = 'Enter a valid date.'
  }
  if (validDate(form.appointment_date) && form.appointment_date > today)
    errors.appointment_date = 'Appointment date cannot be in the future.'
  if (
    validDate(form.retirement_date) &&
    validDate(form.appointment_date) &&
    form.retirement_date <= form.appointment_date
  )
    errors.retirement_date = 'Retirement date must be after appointment date.'
  if (photo) {
    if (
      !['image/jpeg', 'image/png', 'image/webp'].includes(photo.type) ||
      !/\.(jpe?g|png|webp)$/i.test(photo.name)
    )
      errors.profile_photo = 'Choose a JPG, PNG or WebP image.'
    else if (photo.size > 2 * 1024 * 1024) errors.profile_photo = 'Photo must be 2 MB or smaller.'
  }
  return errors
}

export function registrationFieldErrors(source = {}) {
  const errors = Object.fromEntries(
    Object.entries(source).map(([key, messages]) => [
      key,
      Array.isArray(messages) ? messages.join(' ') : String(messages),
    ]),
  )
  if (
    errors.email &&
    /already|taken|exists|registered/i.test(errors.email) &&
    !/username|service number|employee number/i.test(errors.email)
  )
    errors.email = duplicateEmailMessage
  return errors
}

export function registerEmployee(source, photo, resubmit = false) {
  const form = normalizeRegistration(source)
  const body = new FormData()
  for (const field of registrationSections.flatMap((section) => section.fields)) {
    if (field.executiveOnly && form.employee_category !== 'executive') continue
    if (form[field.key]) body.append(field.key, form[field.key])
  }
  if (resubmit) body.append('application_email', form.application_email || form.email)
  if (photo) body.append('profile_photo', photo)
  return apiRequest(resubmit ? '/employee/application/resubmit' : '/employee/register', {
    method: 'POST',
    body,
    expectedStatus: resubmit ? 200 : 201,
  })
}
