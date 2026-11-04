import { test } from 'node:test'
import assert from 'node:assert/strict'
import {
  registerEmployee,
  validateRegistration,
  normalizeRegistration,
  registrationFieldErrors,
  duplicateEmailMessage,
  normalizeEnglishWords,
  normalizeEmployeeNumber,
} from '../src/services/employeeRegistration.js'
import { apiRequest } from '../src/services/api.js'

const validForm = () => ({
  full_name: 'Test Employee',
  full_name_si: 'පරීක්ෂණ නම',
  designation: 'Officer',
  designation_si: 'නිලධාරී',
  employee_category: 'labor',
  service_no: 'SERVICE-001',
  appointment_date: '2020-01-01',
  retirement_date: '2040-01-01',
  gender: 'male',
  requested_letter_variant: 'Age55',
  preferred_letter_language: 'English',
  email: 'employee@example.test',
  password: 'registration-test-password',
  password_confirmation: 'registration-test-password',
  executive_grade: '',
  emp_no: 'A0123',
})

test('registration validates required, conditional, date and credential fields', () => {
  assert.deepEqual(validateRegistration(validForm(), null, '2026-10-29'), {})
  const cases = [
    [{ emp_no: '' }, 'emp_no'],
    [{ emp_no: '1234' }, 'emp_no'],
    [{ emp_no: '1234567' }, 'emp_no'],
    [{ emp_no: 'AB-12' }, 'emp_no'],
    [{ emp_no: 'AB 12' }, 'emp_no'],
    [{ full_name_si: '' }, 'full_name_si'],
    [{ designation_si: '' }, 'designation_si'],
    [{ employee_category: 'mixed' }, 'employee_category'],
    [{ employee_category: 'executive' }, 'executive_grade'],
    [{ email: 'invalid' }, 'email'],
    [{ password: 'short' }, 'password'],
    [{ password_confirmation: 'different' }, 'password_confirmation'],
    [{ appointment_date: '2027-01-01' }, 'appointment_date'],
    [{ retirement_date: '2019-01-01' }, 'retirement_date'],
    [{ retirement_date: '2040-02-30' }, 'retirement_date'],
    [{ gender: 'invalid' }, 'gender'],
  ]
  for (const [overrides, key] of cases)
    assert.ok(validateRegistration({ ...validForm(), ...overrides }, null, '2026-10-29')[key], key)
})

test('registration accepts both languages and sends the bilingual preference', async () => {
  const form = { ...validForm(), preferred_letter_language: 'Both' }
  assert.deepEqual(validateRegistration(form, null, '2026-11-03'), {})
  const originalFetch = globalThis.fetch
  globalThis.fetch = async (_url, options) => {
    assert.equal(options.body.get('preferred_letter_language'), 'Both')
    return Response.json({ approval_status: 'pending' }, { status: 201 })
  }
  try {
    await registerEmployee(form)
  } finally {
    globalThis.fetch = originalFetch
  }
})

test('registration rejects unsupported and oversized photos', () => {
  for (const photo of [
    { name: 'photo.svg', type: 'image/svg+xml', size: 100 },
    { name: 'photo.php', type: 'image/jpeg', size: 100 },
    { name: 'photo.jpg', type: 'image/jpeg', size: 2097153 },
  ])
    assert.ok(validateRegistration(validForm(), photo, '2026-10-29').profile_photo)
})

test('registration sends multipart upload without authorization or a manually set content type', async () => {
  const originalFetch = globalThis.fetch
  try {
    const photo = new File(['fixture'], 'photo.png', { type: 'image/png' })
    globalThis.fetch = async (url, options) => {
      assert.ok(url.endsWith('/employee/register'))
      assert.equal(options.method, 'POST')
      assert.equal(options.headers['Content-Type'], undefined)
      assert.equal(options.headers.Authorization, undefined)
      assert.ok(options.body instanceof FormData)
      assert.equal(options.body.get('full_name_si'), 'පරීක්ෂණ නම')
      assert.equal(options.body.get('profile_photo').name, 'photo.png')
      assert.equal(options.body.has('role'), false)
      assert.equal(options.body.has('approval_status'), false)
      assert.equal(options.body.has('executive_grade'), false)
      return new Response(JSON.stringify({ approval_status: 'pending' }), { status: 201 })
    }
    const result = await registerEmployee(
      {
        ...validForm(),
        role: 'admin',
        approval_status: 'approved',
        executive_grade: 'Must be omitted',
      },
      photo,
    )
    assert.equal(result.approval_status, 'pending')
  } finally {
    globalThis.fetch = originalFetch
  }
})

test('registration retains field validation errors returned by the backend', async () => {
  const originalFetch = globalThis.fetch
  try {
    globalThis.fetch = async () =>
      new Response(JSON.stringify({ errors: { email: ['The email has already been taken.'] } }), {
        status: 422,
      })
    await assert.rejects(registerEmployee(validForm(), null), (error) => {
      assert.equal(error.status, 422)
      assert.deepEqual(error.errors.email, ['The email has already been taken.'])
      return true
    })
  } finally {
    globalThis.fetch = originalFetch
  }
})

test('submission normalizes the four fields and omits a grade after leaving Executive', async () => {
  const originalFetch = globalThis.fetch
  const submissions = []
  globalThis.fetch = async (_url, options) => {
    submissions.push(options.body)
    return Response.json({ approval_status: 'pending' }, { status: 201 })
  }
  try {
    const form = {
      ...validForm(),
      full_name: '  NIMNA   DEVINDI ',
      designation: ' manager (hr & administration) ',
      employee_category: 'executive',
      executive_grade: 'a',
      emp_no: ' c0001 ',
    }
    await registerEmployee(form, null)
    assert.equal(submissions[0].get('full_name'), 'Nimna Devindi')
    assert.equal(submissions[0].get('designation'), 'Manager (HR & Administration)')
    assert.equal(submissions[0].get('executive_grade'), 'A')
    assert.equal(submissions[0].get('emp_no'), 'C0001')
    assert.equal(submissions[0].get('service_no'), form.service_no)
    assert.equal(submissions[0].get('password'), form.password)
    await registerEmployee({ ...form, employee_category: 'labor' }, null)
    assert.equal(submissions[1].has('executive_grade'), false)
  } finally {
    globalThis.fetch = originalFetch
  }
})

test('login displays the pending approval message without authenticating', async () => {
  const originalFetch = globalThis.fetch
  try {
    globalThis.fetch = async () =>
      new Response(
        JSON.stringify({ message: 'Your account is awaiting administrator approval.' }),
        { status: 403 },
      )
    await assert.rejects(
      apiRequest('/login', {
        method: 'POST',
        body: { username: 'test.employee', password: 'registration-test-password' },
      }),
      (error) => {
        assert.equal(error.status, 403)
        assert.equal(error.message, 'Your account is awaiting administrator approval.')
        return true
      },
    )
  } finally {
    globalThis.fetch = originalFetch
  }
})

test('rejected applicants resubmit corrections without opening an authenticated session', async () => {
  const originalFetch = globalThis.fetch
  try {
    globalThis.fetch = async (url, options) => {
      assert.ok(url.endsWith('/employee/application/resubmit'))
      assert.equal(options.headers.Authorization, undefined)
      assert.equal(options.body.get('application_email'), 'employee@example.test')
      assert.equal(options.body.get('full_name_si'), 'පරීක්ෂණ නම')
      assert.equal(options.body.has('approval_status'), false)
      return new Response(JSON.stringify({ approval_status: 'pending' }), { status: 200 })
    }
    const result = await registerEmployee(validForm(), null, true)
    assert.equal(result.approval_status, 'pending')
  } finally {
    globalThis.fetch = originalFetch
  }
})

test('safe normalization preserves passphrases, leading zeros, internal hyphens and Sinhala joiners', () => {
  const form = validForm()
  const normalized = normalizeRegistration({
    ...form,
    email: '  Employee.Name+letters@GMAIL.COM  ',
    service_no: '  g16-75  ',
    full_name: '  NIMNA  DEVINDI  ',
    designation: '  Manager  (HR & Administration)  ',
    designation_si: 'ප්‍රධාන කළමනාකරු',
    password: '  a long passphrase  ',
    password_confirmation: '  a long passphrase  ',
    emp_no: 'a00001',
  })
  assert.equal(normalized.email, 'employee.name+letters@gmail.com')
  assert.equal(normalized.service_no, 'G16-75')
  assert.equal(normalized.full_name, 'Nimna Devindi')
  assert.equal(normalized.designation, 'Manager (HR & Administration)')
  assert.equal(normalized.designation_si, 'ප්‍රධාන කළමනාකරු')
  assert.equal(normalized.emp_no, 'A00001')
  assert.equal(normalized.password, '  a long passphrase  ')
  assert.equal(form.service_no, 'SERVICE-001')
})

test('service numbers accept valid hyphens and reject invalid scripts, separators and lengths', () => {
  for (const service_no of ['G16-75', 'g16-75', 'A123', 'AB12-45'])
    assert.equal(
      validateRegistration({ ...validForm(), service_no }, null).service_no,
      undefined,
      service_no,
    )
  for (const service_no of [
    'G16 75',
    '16-75',
    'G16@75',
    'G',
    '-G16',
    'G16-',
    'G16--75',
    'Gක',
    'G😀',
    'G' + '1'.repeat(20),
    'ß123',
  ])
    assert.ok(validateRegistration({ ...validForm(), service_no }, null).service_no, service_no)
})

test('English and Sinhala titles accept only their scripts and meaningful punctuation', () => {
  for (const designation of [
    'Manager',
    'Chief Manager',
    'Manager (HR & Administration)',
    'Assistant Manager - Operations',
    "Director's Office / HR, Acting.",
  ])
    assert.equal(
      validateRegistration({ ...validForm(), designation }, null).designation,
      undefined,
      designation,
    )
  for (const designation of ['කළමනාකරු', 'Manager123', 'Manager😀', 'Manager@HR', '() --'])
    assert.ok(validateRegistration({ ...validForm(), designation }, null).designation, designation)
  for (const designation_si of [
    'කළමනාකරු',
    'ප්‍රධාන කළමනාකරු',
    'කළමනාකරු (වැඩ) / ප්‍රධාන',
    'ප්\u200cරධාන',
  ])
    assert.equal(
      validateRegistration({ ...validForm(), designation_si }, null).designation_si,
      undefined,
      designation_si,
    )
  for (const designation_si of [
    'Manager',
    'කළමනාකරු123',
    'කළමනාකරු😀',
    'කළමනාකරු@',
    'කළමනාකරු෧',
    '\u200d',
    '()',
  ])
    assert.ok(
      validateRegistration({ ...validForm(), designation_si }, null).designation_si,
      designation_si,
    )
})

test('English names allow letters and spaces only while Sinhala validation stays unchanged', () => {
  for (const full_name of ['Nimna Devindi', 'Lahiru Kalana Perera', 'Kasun Perera'])
    assert.equal(validateRegistration({ ...validForm(), full_name }, null).full_name, undefined)
  for (const full_name of [
    'Jane2',
    'Jane😀',
    'නම',
    '--',
    "A. O'Neil-Silva",
    'Anne-Marie Smith',
    'D’Souza',
    'Nimna @ Devindi',
  ])
    assert.ok(validateRegistration({ ...validForm(), full_name }, null).full_name)
  for (const full_name_si of ['නම123', 'Name', 'නම😀'])
    assert.ok(validateRegistration({ ...validForm(), full_name_si }, null).full_name_si)
})

test('employee numbers start with an English letter and contain five or six alphanumeric characters', () => {
  for (const emp_no of ['C1234', 'C12345', 'A0001', 'B12C3', 'AB123', 'ab123', 'c1234'])
    assert.equal(validateRegistration({ ...validForm(), emp_no }, null).emp_no, undefined)
  for (const emp_no of [
    '1',
    '0000001',
    'ABC0017',
    '12-345',
    '12 345',
    '123٤٥',
    '12345',
    'C123',
    'C123456',
    'C12-34',
    'C12 34',
    'C12@34',
    'ච1234',
    'C😀123',
  ])
    assert.ok(validateRegistration({ ...validForm(), emp_no }, null).emp_no)
})

test('live English capitalization preserves spaces and capitalizes each new word', () => {
  for (const value of ['s', 'senior  manager', 'senior       manager', ' nimna  devindi ']) {
    const expected = {
      s: 'S',
      'senior  manager': 'Senior  Manager',
      'senior       manager': 'Senior       Manager',
      ' nimna  devindi ': ' Nimna  Devindi ',
    }[value]
    const normalized = normalizeEnglishWords(value, { typing: true })
    assert.equal(normalized, expected)
    assert.equal(normalized.length, value.length)
  }
})

test('shared English normalization handles case, spacing, title punctuation and HR', () => {
  for (const value of ['nimna devindi', 'NIMNA DEVINDI', ' Nimna   Devindi ']) {
    assert.equal(normalizeEnglishWords(value), 'Nimna Devindi')
    assert.equal(
      validateRegistration({ ...validForm(), full_name: value }, null).full_name,
      undefined,
    )
  }
  for (const [value, expected] of [
    ['senior manager', 'Senior Manager'],
    ['Senior manager', 'Senior Manager'],
    ['SENIOR MANAGER', 'Senior Manager'],
    ['assistant manager - operations', 'Assistant Manager - Operations'],
    ['manager (hr & administration)', 'Manager (HR & Administration)'],
    ['deputy manager / operations', 'Deputy Manager / Operations'],
    ["director's office / HR, acting.", "Director's Office / HR, Acting."],
  ]) {
    assert.equal(normalizeRegistration({ designation: value }).designation, expected)
    assert.equal(
      validateRegistration({ ...validForm(), designation: value }, null).designation,
      undefined,
    )
  }
})

test('executive grade requires exactly one English letter only for Executive employees', () => {
  for (const executive_grade of ['A', 'a', 'B', 'z']) {
    const form = { ...validForm(), employee_category: 'executive', executive_grade }
    assert.equal(validateRegistration(form, null).executive_grade, undefined)
    assert.equal(normalizeRegistration(form).executive_grade, executive_grade.toUpperCase())
  }
  for (const executive_grade of ['', 'AA', 'A1', '1', 'A-', 'අ', ' A', 'A ', '😀'])
    assert.ok(
      validateRegistration(
        { ...validForm(), employee_category: 'executive', executive_grade },
        null,
      ).executive_grade,
    )
  for (const employee_category of ['labor', 'non-labor']) {
    const form = { ...validForm(), employee_category, executive_grade: 'AA' }
    assert.equal(normalizeRegistration(form).executive_grade, '')
    assert.equal(validateRegistration(form, null).executive_grade, undefined)
  }
})

test('employee number normalization preserves strings and rejects invalid content without silently repairing it', () => {
  assert.equal(normalizeEmployeeNumber(' c1234 '), 'C1234')
  assert.equal(normalizeEmployeeNumber('ab123'), 'AB123')
  assert.equal(normalizeEmployeeNumber('a0001'), 'A0001')
  for (const value of ['C123456', 'C12-34', 'C12 34', 'C12@34']) {
    assert.equal(normalizeEmployeeNumber(value), value)
    assert.ok(validateRegistration({ ...validForm(), emp_no: value }, null).emp_no)
  }
})

test('email rejects malformed addresses without Gmail-specific canonicalization', () => {
  assert.equal(
    validateRegistration({ ...validForm(), email: ' Test.Name+slpa@GMAIL.COM ' }, null).email,
    undefined,
  )
  for (const email of [
    'a b@gmail.com',
    'a@@gmail.com',
    'a..b@gmail.com',
    '.a@gmail.com',
    'a@gmail',
    'a@-gmail.com',
    'a'.repeat(65) + '@gmail.com',
    'a@' + 'b'.repeat(250) + '.com',
  ])
    assert.equal(
      validateRegistration({ ...validForm(), email }, null).email,
      'Enter a valid email address.',
    )
})

test('dates reject impossible dates, future appointment and non-increasing retirement', () => {
  for (const appointment_date of ['2025-02-29', '2026-04-31', '0000-01-01', '2027-01-01'])
    assert.ok(
      validateRegistration({ ...validForm(), appointment_date }, null, '2026-11-03')
        .appointment_date,
    )
  assert.equal(
    validateRegistration({ ...validForm(), appointment_date: '2024-02-29' }, null, '2026-11-03')
      .appointment_date,
    undefined,
  )
  assert.ok(
    validateRegistration({ ...validForm(), retirement_date: '2020-01-01' }, null).retirement_date,
  )
})

test('backend duplicate errors remain inline and ambiguous identifier conflicts stay accurate', () => {
  const errors = registrationFieldErrors({
    email: ['The email has already been taken.'],
    emp_no: ['This employee number is already registered.'],
    service_no: ['The service number has already been taken.'],
  })
  assert.equal(errors.email, duplicateEmailMessage)
  assert.equal(errors.emp_no, 'This employee number is already registered.')
  assert.equal(errors.service_no, 'The service number has already been taken.')
  const ambiguous = 'The username, email, service number, or employee number is already registered.'
  assert.equal(registrationFieldErrors({ email: [ambiguous] }).email, ambiguous)
})
