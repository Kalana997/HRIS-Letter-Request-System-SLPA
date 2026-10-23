<script setup>
import AdminIcon from './AdminIcon.vue'
defineProps({ label: String, icon: String, tone: String, value: { type: Number, default: null }, loading: Boolean })
</script>
<template>
  <article class="admin-stat" :class="'tone-' + tone" :aria-busy="loading">
    <div class="admin-stat-heading">
      <span>{{ label }}</span
      ><span class="admin-stat-icon"><AdminIcon :name="icon" /></span>
    </div>
    <span v-if="loading" class="admin-stat-skeleton" aria-hidden="true"></span>
    <strong v-else :aria-label="loading ? 'Loading count' : value == null ? 'Data unavailable' : undefined">{{ loading ? '…' : value ?? '—' }}</strong><small>{{ loading ? 'Loading...' : value == null ? 'Data unavailable' : 'Current total' }}</small>
  </article>
</template>
