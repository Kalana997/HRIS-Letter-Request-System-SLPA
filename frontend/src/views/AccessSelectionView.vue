<script setup>
import { onMounted, onBeforeUnmount } from 'vue'
import AuthLayout from '@/components/AuthLayout.vue'

const cards = new Map()
let motionPreference
let pointerPreference

function resetCard(card) {
  const state = cards.get(card)
  if (state?.frame) cancelAnimationFrame(state.frame)
  cards.delete(card)
  card.classList.remove('is-pointer-active')
  for (const property of ['--tilt-x', '--tilt-y', '--mouse-x', '--mouse-y']) {
    card.style.removeProperty(property)
  }
}

function resetAll() {
  for (const card of cards.keys()) resetCard(card)
}

function canTilt(event) {
  return (
    event.pointerType === 'mouse' &&
    window.innerWidth > 960 &&
    pointerPreference?.matches &&
    !motionPreference?.matches
  )
}

function enterCard(event) {
  if (!canTilt(event)) return
  const card = event.currentTarget
  resetCard(card)
  cards.set(card, { bounds: card.getBoundingClientRect(), frame: 0, x: 0.5, y: 0.5 })
  card.classList.add('is-pointer-active')
  moveCard(event)
}

function moveCard(event) {
  const card = event.currentTarget
  if (!canTilt(event)) {
    resetCard(card)
    return
  }
  const state = cards.get(card)
  if (!state) return
  state.x = Math.max(0, Math.min(1, (event.clientX - state.bounds.left) / state.bounds.width))
  state.y = Math.max(0, Math.min(1, (event.clientY - state.bounds.top) / state.bounds.height))
  if (state.frame) return
  state.frame = requestAnimationFrame(() => {
    state.frame = 0
    card.style.setProperty('--tilt-x', `${(0.5 - state.y) * 4}deg`)
    card.style.setProperty('--tilt-y', `${(state.x - 0.5) * 6}deg`)
    card.style.setProperty('--mouse-x', `${state.x * 100}%`)
    card.style.setProperty('--mouse-y', `${state.y * 100}%`)
  })
}

onMounted(() => {
  motionPreference = window.matchMedia('(prefers-reduced-motion: reduce)')
  pointerPreference = window.matchMedia('(hover: hover) and (pointer: fine)')
  motionPreference.addEventListener('change', resetAll)
  pointerPreference.addEventListener('change', resetAll)
  window.addEventListener('resize', resetAll)
  window.addEventListener('blur', resetAll)
})

onBeforeUnmount(() => {
  resetAll()
  motionPreference?.removeEventListener('change', resetAll)
  pointerPreference?.removeEventListener('change', resetAll)
  window.removeEventListener('resize', resetAll)
  window.removeEventListener('blur', resetAll)
})
</script>

<template>
  <AuthLayout class="access-page">
    <section class="access-panel" aria-label="Choose your portal">
      <div class="access-options">
        <section
          class="access-option access-employee"
          aria-labelledby="employee-access"
          @pointerenter="enterCard"
          @pointermove="moveCard"
          @pointerleave="resetCard($event.currentTarget)"
          @pointercancel="resetCard($event.currentTarget)"
        >
          <div class="access-icon" aria-hidden="true">
            <svg
              viewBox="0 0 32 32"
              fill="none"
              stroke="currentColor"
              stroke-width="1.5"
              stroke-linecap="round"
              stroke-linejoin="round"
            >
              <circle cx="16" cy="10" r="5" />
              <path d="M6 27v-3a10 10 0 0 1 20 0v3M11 27h10" />
            </svg>
          </div>
          <h2 id="employee-access">EMPLOYEE PORTAL</h2>
          <p class="access-description">Request, track and manage official employee letters.</p>
          <RouterLink class="access-cta" to="/employee/login"
            >Continue as Employee
            <svg
              class="access-arrow"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="1.8"
              stroke-linecap="round"
              stroke-linejoin="round"
              aria-hidden="true"
            >
              <path d="M5 12h14m-6-6 6 6-6 6" /></svg
          ></RouterLink>
        </section>
        <section
          class="access-option access-admin"
          aria-labelledby="admin-access"
          @pointerenter="enterCard"
          @pointermove="moveCard"
          @pointerleave="resetCard($event.currentTarget)"
          @pointercancel="resetCard($event.currentTarget)"
        >
          <div class="access-icon" aria-hidden="true">
            <svg
              viewBox="0 0 32 32"
              fill="none"
              stroke="currentColor"
              stroke-width="1.5"
              stroke-linecap="round"
              stroke-linejoin="round"
            >
              <path d="m16 3 11 4v8c0 7-11 14-11 14S5 22 5 15V7l11-4Z" />
              <path d="m11 15 3.5 3.5L21 12" />
            </svg>
          </div>
          <h2 id="admin-access">ADMINISTRATOR PORTAL</h2>
          <p class="access-description">Review, approve and manage employee letter requests.</p>
          <RouterLink class="access-cta" to="/admin/login"
            >Continue as Administrator
            <svg
              class="access-arrow"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="1.8"
              stroke-linecap="round"
              stroke-linejoin="round"
              aria-hidden="true"
            >
              <path d="M5 12h14m-6-6 6 6-6 6" /></svg
          ></RouterLink>
        </section>
      </div>
    </section>
  </AuthLayout>
</template>
