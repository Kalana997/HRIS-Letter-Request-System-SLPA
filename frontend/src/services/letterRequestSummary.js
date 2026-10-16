const present = (value) => value != null && String(value).trim() !== ''
const profileLabels = {
  full_name: 'Full name in English',
  full_name_si: 'Full name in Sinhala',
  designation: 'Designation in English',
  designation_si: 'Designation in Sinhala',
  appointment_date: 'Appointment date',
  retirement_date: 'Retirement date',
  service_no: 'Service number',
  emp_no: 'Employee number',
  gender: 'Gender',
  english_pronoun: 'English pronoun',
  sinhala_honorific: 'Sinhala honorific',
}
const recipientLabels = {
  recipient_organization_head: 'Recipient designation',
  recipient_address_line_1: 'Recipient address line 1',
  recipient_address_line_2: 'Recipient address line 2',
  recipient_address_line_3: 'Recipient address line 3',
  recipient_name: 'Recipient organization',
  recipient_salutation: 'Recipient salutation',
}
export function missingRequestFields(requirements, values) {
  return (requirements?.required_fields || []).filter(
    (field) => field.required && !present(values[field.key]),
  )
}
export function requestDetailGroups(requirements) {
  const fields = requirements?.required_fields || []
  return (requirements?.templates || []).map((template) => ({
    ...template,
    fields: fields
      .filter((field) => (template.required_fields || []).some((item) => item.key === field.key))
      .map((field) => ({ ...field, type: field.input_type })),
  }))
}
export function summarizeLetterRequest(requirements, values) {
  const employee = new Map(),
    administrator = new Map(),
    recipientDefaults = new Map(),
    resolvedRecipientKeys = new Set(),
    recipients = []
  for (const template of requirements?.templates || []) {
    const recipientFields = new Map()
    for (const field of template.automatically_populated || []) {
      if (!present(field.value)) continue
      const recipientKey =
        field.recipient_key ||
        (field.source === 'REQUEST_DATA' && String(field.origin || '').includes('.recipient_')
          ? String(field.origin).split('.').at(-1)
          : null)
      const isRecipient = Boolean(recipientKey) || field.source === 'RECIPIENT_DATA'
      const label =
        field.label ||
        recipientLabels[recipientKey] ||
        profileLabels[field.origin?.replace('employee.', '')] ||
        field.placeholder
      const entry = {
        key: `${field.source}:${field.placeholder}:${field.value}`,
        label,
        value: field.value,
      }
      if (field.source === 'EMPLOYEE_DATA' && !isRecipient) employee.set(entry.key, entry)
      if (field.source === 'ADMIN_DATA' && !isRecipient) administrator.set(entry.key, entry)
      if (isRecipient) {
        if (
          recipientKey &&
          (template.required_fields || []).some((item) => item.key === recipientKey) &&
          present(values[recipientKey])
        ) {
          entry.value = String(values[recipientKey]).trim()
        }
        if (recipientKey) resolvedRecipientKeys.add(recipientKey)
        if (template.recipient?.selected) recipientFields.set(entry.key, entry)
        else recipientDefaults.set(entry.key, entry)
      }
    }
    if (template.recipient?.selected)
      recipients.push({
        ...template.recipient.selected,
        template_id: template.template_id,
        template_name: template.template_name,
        resolvedFields: [...recipientFields.values()],
      })
  }
  const entered = (requirements?.required_fields || [])
    .filter((field) => present(values[field.key]))
    .map((field) => ({
      key: field.key,
      label: field.label,
      value: String(values[field.key]).trim(),
    }))
  return {
    employee: [...employee.values()],
    administrator: [...administrator.values()],
    recipients,
    recipientDefaults: [...recipientDefaults.values()],
    recipientEntries: entered.filter(
      (field) => field.key.startsWith('recipient_') && !resolvedRecipientKeys.has(field.key),
    ),
    additional: entered.filter((field) => !field.key.startsWith('recipient_')),
  }
}
