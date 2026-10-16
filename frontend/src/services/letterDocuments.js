import { ApiError } from './api'

export function finalDocuments(value) {
  if (!Array.isArray(value)) return []
  return value.filter(item => item && ['id', 'template_code', 'template_name'].every(key =>
    typeof item[key] === 'string' && item[key].trim()) &&
    Array.isArray(item.format_available) && item.format_available.includes('pdf'))
    .map(({ id, template_code, template_name }) => ({ id, template_code, template_name, format_available: ['pdf'] }))
}

export async function validatedPdf(blob) {
  if (!(blob instanceof Blob) || !blob.size || blob.type.split(';')[0].toLowerCase() !== 'application/pdf' ||
    await blob.slice(0, 5).text() !== '%PDF-') {
    throw new ApiError('The approved letter PDF is currently unavailable.')
  }
  return blob
}

export function pdfFilename(trackingId, templateCode) {
  return `${trackingId}_${templateCode}`.replace(/[^a-zA-Z0-9_-]/g, '_').slice(0, 180) + '.pdf'
}
