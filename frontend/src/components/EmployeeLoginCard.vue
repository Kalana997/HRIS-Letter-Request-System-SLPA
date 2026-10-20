<script setup>
import { onMounted, onBeforeUnmount } from 'vue'

let card = null
let bounds = null
let frame = 0
let x = 0.5
let y = 0.5
let motion
let pointer

function reset() {
  if (frame) cancelAnimationFrame(frame)
  frame = 0
  bounds = null
  card?.classList.remove('employee-card-hover')
  card?.style.removeProperty('--employee-tilt-x')
  card?.style.removeProperty('--employee-tilt-y')
}

function move(event) {
  if (
    event.pointerType !== 'mouse' ||
    motion?.matches ||
    !pointer?.matches ||
    window.innerWidth <= 760
  ) {
    reset()
    return
  }
  if (!bounds) return
  x = Math.max(0, Math.min(1, (event.clientX - bounds.left) / bounds.width))
  y = Math.max(0, Math.min(1, (event.clientY - bounds.top) / bounds.height))
  if (frame) return
  frame = requestAnimationFrame(() => {
    frame = 0
    card.style.setProperty('--employee-tilt-x', `${(0.5 - y) * 3}deg`)
    card.style.setProperty('--employee-tilt-y', `${(x - 0.5) * 4}deg`)
  })
}

function enter(event) {
  card = event.currentTarget
  reset()
  if (
    event.pointerType !== 'mouse' ||
    motion?.matches ||
    !pointer?.matches ||
    window.innerWidth <= 760
  )
    return
  bounds = card.getBoundingClientRect()
  card.classList.add('employee-card-hover')
  move(event)
}

onMounted(() => {
  motion = window.matchMedia('(prefers-reduced-motion: reduce)')
  pointer = window.matchMedia('(hover: hover) and (pointer: fine)')
  motion.addEventListener('change', reset)
  pointer.addEventListener('change', reset)
  window.addEventListener('resize', reset)
  window.addEventListener('blur', reset)
})
onBeforeUnmount(() => {
  reset()
  motion?.removeEventListener('change', reset)
  pointer?.removeEventListener('change', reset)
  window.removeEventListener('resize', reset)
  window.removeEventListener('blur', reset)
})
</script>

<template>
  <section @pointerenter="enter" @pointermove="move" @pointerleave="reset" @pointercancel="reset">
    <slot />
  </section>
</template>
