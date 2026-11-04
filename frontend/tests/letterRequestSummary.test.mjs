import test from 'node:test'
import assert from 'node:assert/strict'
import {
  summarizeLetterRequest,
  missingRequestFields,
  requestDetailGroups,
} from '../src/services/letterRequestSummary.js'

test('language panels contain only their request fields and exclude fixed template data', () => {
  const requirements = {
    required_fields: [
      { key: 'purpose', input_type: 'textarea', required: true },
      { key: 'english_note', input_type: 'text' },
    ],
    templates: [
      { template_id: 'en', required_fields: [{ key: 'purpose' }, { key: 'english_note' }], automatically_populated: [{ key: 'address', value: 'Fixed address' }] },
      { template_id: 'si', required_fields: [{ key: 'purpose' }] },
      { template_id: 'fixed', required_fields: [] },
    ],
  }
  const groups = requestDetailGroups(requirements)
  assert.deepEqual(groups.map(group => group.fields.map(field => field.key)), [['purpose', 'english_note'], ['purpose'], []])
  assert.equal(groups[0].fields[0].type, 'textarea')
  assert.deepEqual(requestDetailGroups(null), [])
  assert.deepEqual(missingRequestFields(requirements, { purpose: 'Travel' }), [])
})

test('does not render empty recipient rows as entered additional information', () => {
  const requirements = {
    required_fields: [
      'organization_head',
      'address_line_1',
      'address_line_2',
      'address_line_3',
    ].map((key) => ({ key: `recipient_${key}`, label: key, required: true })),
    templates: [],
  }
  const summary = summarizeLetterRequest(requirements, {})
  assert.deepEqual(summary.recipientEntries, [])
  assert.deepEqual(summary.additional, [])
  assert.equal(missingRequestFields(requirements, {}).length, 4)
})
test('keeps approved employee and recipient details in separate summary sections', () => {
  const recipient = {
    id: 'approved-branch',
    name: 'Test-only Branch',
    address_line_1: 'Test-only Address',
  }
  const requirements = {
    templates: [
      {
        template_id: 'template-one',
        template_name: 'Age 60',
        recipient: { selected: recipient },
        automatically_populated: [
          {
            source: 'EMPLOYEE_DATA',
            placeholder: 'Retirement_Date',
            origin: 'employee.retirement_date',
            value: '17 December 2026',
          },
          { source: 'RECIPIENT_DATA', placeholder: 'Add1', value: 'Test-only Address' },
          { source: 'ADMIN_DATA', placeholder: 'Reference', value: 'TEST-ONLY-REF' },
        ],
      },
    ],
    required_fields: [],
  }
  const summary = summarizeLetterRequest(requirements, {})
  assert.equal(summary.employee.length, 1)
  assert.equal(summary.employee[0].label, 'Retirement date')
  assert.equal(summary.employee[0].value, '17 December 2026')
  assert.equal(summary.recipients[0].address_line_1, 'Test-only Address')
  assert.equal(summary.administrator[0].value, 'TEST-ONLY-REF')
  assert.deepEqual(summary.additional, [])
})
test('includes only current genuine entered fields and preserves drafts without displaying unrelated values', () => {
  const values = {
    purpose: ' Housing ',
    recipient_reference: 'REF-1',
    stale: 'Old template draft',
    optional_note: ' ',
  }
  const requirements = {
    required_fields: [
      { key: 'purpose', label: 'Purpose', required: true },
      { key: 'recipient_reference', label: 'Recipient reference', required: false },
      { key: 'optional_note', label: 'Optional note', required: false },
    ],
  }
  const summary = summarizeLetterRequest(requirements, values)
  assert.deepEqual(summary.additional, [{ key: 'purpose', label: 'Purpose', value: 'Housing' }])
  assert.deepEqual(summary.recipientEntries, [
    { key: 'recipient_reference', label: 'Recipient reference', value: 'REF-1' },
  ])
  assert.deepEqual(missingRequestFields(requirements, values), [])
  assert.equal(values.stale, 'Old template draft')
})
test('a missing required field blocks readiness while optional blank fields do not', () => {
  const requirements = {
    required_fields: [
      { key: 'purpose', label: 'Purpose', required: true },
      { key: 'note', label: 'Note', required: false },
    ],
  }
  assert.deepEqual(
    missingRequestFields(requirements, { purpose: ' ' }).map((field) => field.key),
    ['purpose'],
  )
  assert.deepEqual(missingRequestFields(requirements, { purpose: 'Housing' }), [])
})

test('shows approved recipient defaults even when no selector is needed', () => {
  const requirements = {
    required_fields: [],
    templates: [
      {
        template_id: 'fixed-settings',
        recipient: { mode: 'unconfigured', selected: null },
        automatically_populated: [
          {
            source: 'REQUEST_DATA',
            placeholder: 'Add1',
            origin: 'config.request_defaults.recipient_address_line_1',
            value: 'Test-only Approved Default',
          },
        ],
      },
    ],
  }
  const summary = summarizeLetterRequest(requirements, {})
  assert.equal(summary.recipientDefaults[0].label, 'Recipient address line 1')
  assert.equal(summary.recipientDefaults[0].value, 'Test-only Approved Default')
  assert.deepEqual(summary.recipientEntries, [])
  assert.deepEqual(summary.additional, [])
})

test('recipient preview uses the resolved DOCX slots rather than unused approved address fields', () => {
  const requirements = {
    required_fields: [],
    templates: [
      {
        template_id: 'mapped-recipient',
        template_name: 'Mapped letter',
        recipient: {
          selected: {
            id: 'approved',
            name: 'Test-only Branch',
            address_line_1: 'Line one',
            address_line_2: 'Unused line two',
          },
        },
        automatically_populated: [
          {
            placeholder: 'Add1',
            source: 'ADMIN_DATA',
            recipient_key: 'recipient_address_line_1',
            label: 'Recipient address line 1',
            value: 'Approved literal',
          },
          {
            placeholder: 'Add2',
            source: 'RECIPIENT_DATA',
            recipient_key: 'recipient_address_line_2',
            value: 'Line one',
          },
          {
            placeholder: 'Add3',
            source: 'RECIPIENT_DATA',
            recipient_key: 'recipient_address_line_3',
            value: '',
          },
        ],
      },
    ],
  }
  const summary = summarizeLetterRequest(requirements, {})
  assert.deepEqual(
    summary.recipients[0].resolvedFields.map(({ label, value }) => ({ label, value })),
    [
      { label: 'Recipient address line 1', value: 'Approved literal' },
      { label: 'Recipient address line 2', value: 'Line one' },
    ],
  )
  assert.deepEqual(summary.administrator, [])
  assert.deepEqual(summary.recipientDefaults, [])
})

test('recipient summary shows only explicitly permitted corrections as the effective value', () => {
  const requirements = {
    required_fields: [{ key: 'recipient_address_line_1', label: 'Address', required: false }],
    templates: [
      {
        template_id: 'override',
        required_fields: [{ key: 'recipient_address_line_1', required: false }],
        recipient: { selected: { id: 'approved', name: 'Test-only Branch' } },
        automatically_populated: [
          {
            placeholder: 'Add1',
            source: 'RECIPIENT_DATA',
            recipient_key: 'recipient_address_line_1',
            value: 'Approved address',
          },
        ],
      },
    ],
  }
  const summary = summarizeLetterRequest(requirements, {
    recipient_address_line_1: ' Permitted correction ',
  })
  assert.equal(summary.recipients[0].resolvedFields[0].value, 'Permitted correction')
  assert.deepEqual(summary.recipientEntries, [])
  requirements.templates[0].required_fields = []
  assert.equal(
    summarizeLetterRequest(requirements, { recipient_address_line_1: 'Unpermitted value' })
      .recipients[0].resolvedFields[0].value,
    'Approved address',
  )
})
