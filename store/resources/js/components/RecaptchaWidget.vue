<template>
  <div class="space-y-2">
    <span class="block text-sm font-semibold text-slate-700">Google reCAPTCHA</span>
    <div ref="viewport" class="recaptcha-viewport">
      <div ref="container" class="recaptcha-widget"></div>
    </div>
    <p v-if="error" role="alert" class="text-sm text-red-700">{{ error }}</p>
  </div>
</template>

<script setup>
import { onMounted, onUnmounted, ref } from 'vue'
import { API_BASE_URL } from '@/services/runtimeConfig'

const props = defineProps({
  modelValue: { type: String, default: '' },
  siteKey: { type: String, default: '' },
})
const emit = defineEmits(['update:modelValue'])
const viewport = ref(null)
const container = ref(null)
const error = ref('')
let widgetId = null
let active = true
let script = null
let timeout = null
let resizeObserver = null
const controller = new AbortController()

const resizeRecaptcha = () => {
  if (!viewport.value || !container.value) return
  const scale = viewport.value.clientWidth / 304
  container.value.style.transform = `scale(${scale})`
  viewport.value.style.height = `${78 * scale}px`
}

const reset = () => {
  emit('update:modelValue', '')
  if (widgetId !== null && window.grecaptcha?.reset) {
    window.grecaptcha.reset(widgetId)
  }
}

defineExpose({ reset })

const showError = () => {
  if (active) {
    error.value = 'Verification is unavailable. Please refresh or contact support.'
  }
}

const render = (siteKey) => {
  if (!active || widgetId !== null || !container.value || !window.grecaptcha?.render) return
  clearTimeout(timeout)
  try {
    widgetId = window.grecaptcha.render(container.value, {
      sitekey: siteKey,
      callback: (token) => {
        error.value = ''
        emit('update:modelValue', token || '')
      },
      'expired-callback': () => emit('update:modelValue', ''),
      'error-callback': () => {
        emit('update:modelValue', '')
        showError()
      },
    })
  } catch (exception) {
    showError()
  }
}

let onScriptLoad = null

onMounted(async () => {
  resizeRecaptcha()
  if (window.ResizeObserver) {
    resizeObserver = new ResizeObserver(resizeRecaptcha)
    resizeObserver.observe(viewport.value)
  } else {
    window.addEventListener('resize', resizeRecaptcha)
  }
  try {
    let siteKey = props.siteKey.trim()
    if (!siteKey) {
      timeout = window.setTimeout(() => controller.abort(), 10000)
      const response = await fetch(`${API_BASE_URL}/auth/registration-config`, {
        headers: { Accept: 'application/json' },
        signal: controller.signal,
      })
      if (!response.ok) throw new Error('Unable to load verification configuration')
      const data = await response.json()
      clearTimeout(timeout)
      siteKey = String(data?.data?.recaptcha_site_key || '').trim()
    }
    if (!active) return
    if (!siteKey) {
      showError()
      return
    }

    onScriptLoad = () => {
      if (window.grecaptcha?.ready) {
        window.grecaptcha.ready(() => render(siteKey))
      } else {
        render(siteKey)
      }
    }
    if (window.grecaptcha?.render) {
      onScriptLoad()
      return
    }

    script = document.querySelector('script[src^="https://www.google.com/recaptcha/api.js"]')
    if (!script) {
      script = document.createElement('script')
      script.src = 'https://www.google.com/recaptcha/api.js?render=explicit'
      script.async = true
      script.defer = true
      document.head.appendChild(script)
    }
    script.addEventListener('load', onScriptLoad, { once: true })
    script.addEventListener('error', showError, { once: true })
    timeout = window.setTimeout(showError, 10000)
  } catch (exception) {
    showError()
  }
})

onUnmounted(() => {
  active = false
  if (resizeObserver) resizeObserver.disconnect()
  else window.removeEventListener('resize', resizeRecaptcha)
  controller.abort()
  clearTimeout(timeout)
  if (script && onScriptLoad) script.removeEventListener('load', onScriptLoad)
  if (script) script.removeEventListener('error', showError)
})
</script>

<style scoped>
.recaptcha-viewport { position: relative; width: 100%; min-width: 0; min-height: 78px; }
.recaptcha-widget { position: absolute; top: 0; left: 0; width: 304px; transform-origin: top left; }
</style>
