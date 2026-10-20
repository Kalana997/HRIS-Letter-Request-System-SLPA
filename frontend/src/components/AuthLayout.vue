<script setup>
defineProps({ plain: { type: Boolean, default: false } })
</script>

<template>
  <main class="login-page auth-layout">
    <div v-if="!plain" class="auth-background" aria-hidden="true"></div>
    <slot />
  </main>
</template>

<style scoped>
.auth-layout {
  width: 100%;
}
.auth-background {
  position: absolute;
  inset: 0;
  z-index: -2;
  pointer-events: none;
  background-image: url('../assets/images/slpa-unified-background.png');
  background-size: cover;
  background-position: center center;
  background-repeat: no-repeat;
}
@media (min-width: 961px) {
  .login-page.auth-layout {
    height: 100dvh;
    min-height: 100dvh;
    overflow: hidden;
  }
}
@media (max-width: 960px) {
  .login-page.auth-layout {
    height: auto;
    min-height: 100dvh;
    overflow: clip;
  }
}
</style>
