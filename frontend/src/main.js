import { createApp, watch } from 'vue'
import { createPinia } from 'pinia'

import App from './App.vue'
import router from './router'
import './assets/main.css'
import './assets/ui-system.css'
import { useAuthStore } from './stores/auth'

const app = createApp(App)

app.use(createPinia())
app.use(router)

const auth = useAuthStore()
watch(
  () => auth.token,
  (token) => {
    if (!token && router.currentRoute.value.meta.role)
      router.replace({ name: `${router.currentRoute.value.meta.role}-login` })
  },
)

app.mount('#app')
