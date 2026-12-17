<template>
  <div class="space-y-2">
    <span class="block text-sm font-semibold text-slate-700">Google reCAPTCHA</span>
    <div ref="container" class="min-h-[78px]"></div>
    <p v-if="error" role="alert" class="text-sm text-red-700">{{ error }}</p>
  </div>
</template>

<script setup>
import { onMounted, onUnmounted, ref } from 'vue'
import { API_BASE_URL } from '@/services/runtimeConfig'

defineProps({ modelValue: { type: String, default: '' } })
const emit = defineEmits(['update:modelValue'])
const container = ref(null)
const error = ref('')
let widgetId = null
let active = true
let script = null
let timeout = null
const controller = new AbortController()

const reset = () => {
  emit('update:modelValue', '')
  if (widgetId !== null && window.grecaptcha?.reset) {
    window.grecaptcha.reset(widgetId)
  }
}

defineExpose({ reset })

const showError = () => {
  if (active) {
    error.value = 'Sign-in verification is unavailable. Please refresh or contact support.'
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
  try {
    timeout = window.setTimeout(() => controller.abort(), 10000)
    const response = await fetch(`${API_BASE_URL}/auth/registration-config`, {
      headers: { Accept: 'application/json' },
      signal: controller.signal,
    })
    if (!response.ok) throw new Error('Unable to load verification configuration')
    const data = await response.json()
    clearTimeout(timeout)
    const siteKey = String(data?.data?.recaptcha_site_key || '').trim()
    if (!active) return
    if (!siteKey) {
      showError()
      return
    }

    onScriptLoad = () => render(siteKey)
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
  controller.abort()
  clearTimeout(timeout)
  if (script && onScriptLoad) script.removeEventListener('load', onScriptLoad)
  if (script) script.removeEventListener('error', showError)
})
</script>
