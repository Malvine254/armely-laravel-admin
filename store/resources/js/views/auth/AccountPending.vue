<template>
  <div class="min-h-screen bg-gradient-to-br from-slate-50 via-blue-50 to-slate-100 flex items-center justify-center px-4 py-9">
    <div class="w-full max-w-3xl">
      <div class="bg-white rounded-2xl shadow-xl border border-slate-200 overflow-hidden">
        <div class="bg-amber-50 border-b-2 border-amber-400 px-6 py-5">
          <div class="flex items-start gap-3">
            <div class="flex-shrink-0 w-10 h-10 rounded-full bg-amber-100 flex items-center justify-center mt-0.5">
              <svg class="w-5 h-5 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/>
              </svg>
            </div>
            <div class="flex-1 min-w-0">
              <p class="text-base font-bold text-amber-900 leading-tight">Account pending approval</p>
              <p class="text-sm text-amber-800 mt-1 leading-snug">
                Your company registration is being reviewed by our team.
              </p>
            </div>
          </div>
        </div>

        <div class="p-8">
        <div class="text-center mb-8">
          <div class="mx-auto mb-4 flex h-28 w-28 items-center justify-center">
            <img
              :src="normalizeLocalAssetUrl('/images/logo/armely-store-logo.png')"
              alt="Armely Store"
              class="h-full w-full object-contain"
            >
          </div>
          <h2 class="text-3xl font-bold text-slate-900 mb-2">Thank you</h2>
          <p class="text-slate-600">Your Armely Store account is waiting for activation</p>
        </div>

        <div class="space-y-6">
          <div v-if="email" class="flex items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4">
            <div class="flex h-10 w-10 flex-shrink-0 items-center justify-center rounded-full bg-blue-100">
              <svg class="h-5 w-5 text-[#2F5597]" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
              </svg>
            </div>
            <div class="min-w-0">
              <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Registered email</p>
              <p class="break-all font-semibold text-slate-900">{{ email }}</p>
            </div>
          </div>

          <ul class="space-y-4">
            <li class="flex items-start gap-3">
              <span class="mt-0.5 flex h-6 w-6 flex-shrink-0 items-center justify-center rounded-full bg-green-100">
                <svg class="h-4 w-4 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/>
                </svg>
              </span>
              <p class="text-sm text-slate-700">Your account has been created.</p>
            </li>
            <li class="flex items-start gap-3">
              <span class="mt-0.5 flex h-6 w-6 flex-shrink-0 items-center justify-center rounded-full bg-amber-100">
                <svg class="h-4 w-4 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l2.5 2.5M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                </svg>
              </span>
              <p class="text-sm text-slate-700">An administrator is reviewing your access.</p>
            </li>
            <li class="flex items-start gap-3">
              <span class="mt-0.5 flex h-6 w-6 flex-shrink-0 items-center justify-center rounded-full bg-slate-100">
                <svg class="h-4 w-4 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
                </svg>
              </span>
              <p class="text-sm text-slate-700">You will receive an email once your account is approved.</p>
            </li>
          </ul>

          <p class="rounded-lg bg-blue-50 px-4 py-3 text-sm text-slate-700">
            While you wait, you can browse products. Quotes, orders and transactions unlock after approval.
          </p>

          <div class="flex flex-col gap-3 sm:flex-row">
            <button
              type="button"
              :disabled="signingOut"
              class="flex-1 px-6 py-3 text-white font-semibold rounded-lg transition transform hover:scale-105 active:scale-95 disabled:opacity-70 disabled:cursor-not-allowed disabled:transform-none"
              style="background: linear-gradient(90deg, #2F5597, #1f4788);"
              @click="continueAsGuest"
            >
              {{ signingOut ? 'Please wait...' : 'Continue to the store as a guest' }}
            </button>

            <router-link
              :to="{ name: 'login' }"
              class="flex-1 rounded-lg border-2 border-[#2F5597] px-6 py-3 text-center font-semibold text-[#2F5597] transition hover:bg-blue-50"
            >
              Back to login
            </router-link>
          </div>
        </div>
        </div>
      </div>

      <p class="text-center text-slate-600 text-sm mt-6">Questions about your approval? <a href="mailto:info@armely.com" class="font-semibold" style="color: #2F5597;">Contact support</a></p>
    </div>
  </div>
</template>

<script setup>
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/authStore.js'
import { normalizeLocalAssetUrl } from '@/services/runtimeConfig'

const authStore = useAuthStore()
const route = useRoute()
const router = useRouter()
const email = computed(() => authStore.user?.email || String(route.query.email || ''))
const signingOut = ref(false)

const continueAsGuest = async () => {
  signingOut.value = true
  try {
    await authStore.logout()
  } finally {
    signingOut.value = false
    router.push({ name: 'products' })
  }
}
</script>
