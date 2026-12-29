<template>
  <div class="min-h-screen bg-gradient-to-br from-slate-50 via-blue-50 to-slate-100 flex items-center justify-center px-4 py-9">
    <div class="w-full max-w-md">
      <div class="bg-white rounded-2xl shadow-xl border border-slate-200 p-8 text-center">
        <div class="mx-auto mb-4 flex h-28 w-28 items-center justify-center">
          <img
            :src="normalizeLocalAssetUrl('/images/logo/armely-store-logo.png')"
            alt="Armely Store"
            class="h-full w-full object-contain"
          >
        </div>

        <p class="text-sm font-semibold tracking-wide uppercase" style="color: #2F5597;">Armely Store</p>

        <h2 class="text-2xl font-bold text-slate-900 mb-2">Account Activation</h2>

        <p v-if="message" :class="success ? 'text-green-700' : 'text-amber-700'" class="mb-6" role="status">
          {{ message }}
        </p>

        <form v-if="hasLink && !success" class="space-y-4 text-left" @submit.prevent="activate">
          <p class="text-sm text-slate-600">
            Choose a password to confirm this email address. Your account may still require administrator approval.
          </p>
          <label class="block text-sm font-medium text-slate-700">
            New password
            <input v-model="password" type="password" autocomplete="new-password" required minlength="8"
              class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">
          </label>
          <label class="block text-sm font-medium text-slate-700">
            Confirm password
            <input v-model="passwordConfirmation" type="password" autocomplete="new-password" required minlength="8"
              class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">
          </label>
          <p class="text-xs text-slate-500">Use at least eight characters with uppercase and lowercase letters, a number, and a symbol.</p>
          <button type="submit" :disabled="loading"
            class="w-full rounded-lg bg-[#2F5597] px-6 py-3 font-semibold text-white disabled:opacity-50">
            {{ loading ? 'Confirming...' : 'Confirm email and set password' }}
          </button>
        </form>

        <div v-if="success || !hasLink" class="mt-4">
          <router-link
            to="/login"
            class="inline-block px-6 py-3 text-white font-semibold rounded-lg transition"
            style="background: linear-gradient(90deg, #2F5597, #1f4788);"
          >
            Go to Login
          </router-link>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref } from 'vue'
import { useRoute } from 'vue-router'
import axios from 'axios'
import { API_BASE_URL, normalizeLocalAssetUrl } from '@/services/runtimeConfig'

const route = useRoute()
const token = typeof route.query.token === 'string' ? route.query.token : ''
const email = typeof route.query.email === 'string' ? route.query.email : ''
const hasLink = !!token && !!email
const loading = ref(false)
const success = ref(false)
const message = ref(hasLink ? '' : 'Activation link is missing required information.')
const password = ref('')
const passwordConfirmation = ref('')

const activate = async () => {
  if (loading.value) return
  if (password.value !== passwordConfirmation.value) {
    message.value = 'Passwords do not match.'
    return
  }

  loading.value = true
  message.value = ''
  try {
    const response = await axios.post(`${API_BASE_URL}/auth/activate`, {
      token,
      email,
      password: password.value,
      password_confirmation: passwordConfirmation.value,
    })

    success.value = !!response.data?.success
    message.value = response.data?.message || 'Account activated successfully.'
    password.value = ''
    passwordConfirmation.value = ''
  } catch (error) {
    success.value = false
    message.value = error.response?.data?.errors?.password?.[0]
      || error.response?.data?.message || 'Activation failed. Please request a new activation email.'
  } finally {
    loading.value = false
  }
}
</script>
