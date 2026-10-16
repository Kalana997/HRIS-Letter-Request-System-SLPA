// Editable suggestions, not an authoritative spelling of an employee's name.
const vowels = {
  aa: ['ආ', 'ා'],
  ae: ['ඇ', 'ැ'],
  aee: ['ඈ', 'ෑ'],
  ee: ['ඊ', 'ී'],
  ii: ['ඊ', 'ී'],
  oo: ['ඌ', 'ූ'],
  uu: ['ඌ', 'ූ'],
  ai: ['ඓ', 'ෛ'],
  au: ['ඖ', 'ෞ'],
  a: ['අ', ''],
  e: ['එ', 'ෙ'],
  i: ['ඉ', 'ි'],
  o: ['ඔ', 'ො'],
  u: ['උ', 'ු'],
}
const consonants = {
  ch: 'ච',
  sh: 'ශ',
  th: 'ත',
  dh: 'ද',
  ph: 'ෆ',
  kh: 'ක',
  gh: 'ග',
  ng: 'ංග',
  k: 'ක',
  g: 'ග',
  c: 'ක',
  j: 'ජ',
  t: 'ට',
  d: 'ඩ',
  n: 'න',
  p: 'ප',
  b: 'බ',
  m: 'ම',
  y: 'ය',
  r: 'ර',
  l: 'ල',
  v: 'ව',
  w: 'ව',
  s: 'ස',
  h: 'හ',
  f: 'ෆ',
  z: 'ස',
}
const vowelKeys = Object.keys(vowels).sort((a, b) => b.length - a.length)
const consonantKeys = Object.keys(consonants).sort((a, b) => b.length - a.length)
const conventionalNames = { perera: 'පෙරේරා', silva: 'සිල්වා', de: 'ද', kumara: 'කුමාර' }

function transliterateWord(word) {
  const lower = word.toLowerCase()
  if (conventionalNames[lower]) return conventionalNames[lower]
  let result = ''
  let offset = 0
  while (offset < lower.length) {
    const vowel = vowelKeys.find((key) => lower.startsWith(key, offset))
    if (vowel) {
      result += vowels[vowel][0]
      offset += vowel.length
      continue
    }
    const consonant = consonantKeys.find((key) => lower.startsWith(key, offset))
    if (!consonant) return ''
    result += consonants[consonant]
    offset += consonant.length
    const followingVowel = vowelKeys.find((key) => lower.startsWith(key, offset))
    result += followingVowel ? vowels[followingVowel][1] : '්'
    if (followingVowel) offset += followingVowel.length
  }
  return result
}

export function suggestSinhalaName(english) {
  if (!english.trim()) return ''
  // Preserve initials, separators and Sinhala already entered; never translate a person's name.
  if (/[^a-zA-Z\u0D80-\u0DFF\s.'’-]/u.test(english)) return ''
  let unsupported = false
  const result = english.replace(/[a-z]+/gi, (word, offset) => {
    if (word.length === 1 && english[offset + 1] === '.') return word.toUpperCase()
    const converted = transliterateWord(word)
    if (!converted) unsupported = true
    return converted
  })
  return unsupported ? '' : result
}

// Initial bilingual suggestions; these are not an approved SLPA position catalog.
// References: irrigation.gov.lk/web/images/Publications/Administration_Report_2021_Part_2.pdf
// embassyofsrilankauae.com/downloads/Guideline%20for%20Migrant%20Workers.pdf
export const positionSuggestions = [
  { english: 'Driver', sinhala: 'රියදුරු' },
  { english: 'Clerk', sinhala: 'ලිපිකරු' },
  { english: 'Accountant', sinhala: 'ගණකාධිකාරී' },
  { english: 'Computer Operator', sinhala: 'පරිගණක ක්‍රියාකරු' },
  { english: 'Manager', sinhala: 'කළමනාකරු' },
  { english: 'Officer', sinhala: 'නිලධාරී' },
  { english: 'Engineer', sinhala: 'ඉංජිනේරු' },
]

export function suggestSinhalaPosition(english) {
  const normalized = english.trim().replace(/\s+/g, ' ').toLowerCase()
  const translated = positionSuggestions.find(
    (position) => position.english.toLowerCase() === normalized,
  )?.sinhala
  if (translated) return translated
  const modifiers = { senior: 'ජ්‍යෙෂ්ඨ', assistant: 'සහකාර', chief: 'ප්‍රධාන' }
  const [prefix, ...rest] = normalized.split(' ')
  const baseTitle = positionSuggestions.find(
    (position) => position.english.toLowerCase() === rest.join(' '),
  )
  if (modifiers[prefix] && baseTitle) return `${modifiers[prefix]} ${baseTitle.sinhala}`
  // Unlisted titles receive phonetic script conversion, not an invented translation.
  let unsupported = false
  const suggestion = english.replace(/[a-z]+/gi, (word) => {
    const converted = transliterateWord(word)
    if (!converted) unsupported = true
    return converted
  })
  return unsupported ? '' : suggestion
}

export function suggestSinhalaHonorific(pronoun) {
  return { he: 'මහතා', she: 'මහත්මිය' }[pronoun] || ''
}
