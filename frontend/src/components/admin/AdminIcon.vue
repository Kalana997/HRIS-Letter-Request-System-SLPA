<script setup>
defineProps({ name: String })
const paths = {
  edit: 'm16 3 5 5M4 20l4-1L21 6l-4-4L4 15zM4 20h16',
  dashboard: 'M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h7v7h-7z',
  document: 'M14 2H6v20h14V8zM14 2v6h6M8 13h8M8 17h5',
  employees:
    'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M16 3a4 4 0 0 1 0 8M22 21v-2a4 4 0 0 0-3-4M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0',
  templates: 'M8 3h12v16H8zM4 7v14h12M12 8h4M12 12h4',
  notifications: 'M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4',
  audit: 'M9 3H5v18h14V3h-4M9 2h6v4H9zM8 10h8M8 14h8M8 18h5',
  arrow: 'M5 12h14M13 6l6 6-6 6',
  download: 'M12 3v12M7 10l5 5 5-5M4 16v5h16v-5',
  menu: 'M3 6h18M3 12h18M3 18h18',
  close: 'M6 6l12 12M18 6 6 18',
  logout: 'M9 3H4v18h5M9 12h12M17 8l4 4-4 4',
  pending: 'M12 8v4l3 2M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0',
  approved: 'M8 12l3 3 5-6M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0',
  rejected: 'M8 8l8 8M16 8l-8 8M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0',
  shield: 'M12 3l8 3v6c0 5-8 9-8 9s-8-4-8-9V6zM8 12l3 3 5-6',
  anchor:
    'M12 6v15M8 10h8M3 14a9 9 0 0 0 18 0M3 14l-1 4M21 14l1 4M14 4a2 2 0 1 1-4 0 2 2 0 0 1 4 0',
}
</script>
<template>
  <svg
    viewBox="0 0 24 24"
    fill="none"
    stroke="currentColor"
    stroke-width="1.6"
    stroke-linecap="round"
    stroke-linejoin="round"
    aria-hidden="true"
  >
    <path :d="paths[name] || paths.document" />
  </svg>
</template>
