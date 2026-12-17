import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import axios from 'axios'
import { API_BASE_URL, buildStoreUrl } from '../services/runtimeConfig'
import { AUTH_CONTEXTS, getActiveAuthContext, getAuthContextForPath, getAuthStorageKeys } from '../services/authContext'

export const useAuthStore = defineStore('auth', () => {
  const currentContext = ref(getActiveAuthContext())
  const getStorageKeys = (context = currentContext.value) => getAuthStorageKeys(context)
  const readScopedStorage = (keyName, context = currentContext.value) => {
    const key = getStorageKeys(context)[keyName]
    return key ? (localStorage.getItem(key) || sessionStorage.getItem(key)) : null
  }

  const initialToken = readScopedStorage('token') || null
  const token = ref(initialToken)
  const user = ref(null)
  const accessRestricted = ref(readScopedStorage('restricted') === 'true')
  const forcePasswordChange = ref(readScopedStorage('forcePasswordChange') === 'true')
  const sessionExpiry = ref(null)
  const SESSION_TIMEOUT = 8 * 60 * 60 * 1000 // 8 hours in milliseconds
  const REMEMBER_TIMEOUT = 30 * 24 * 60 * 60 * 1000 // 30 days in milliseconds
  const rememberSession = ref(localStorage.getItem(getStorageKeys().remember) === 'true')
  let _sessionExpiryTimer = null

  const isValidDate = (value) => value instanceof Date && !Number.isNaN(value.getTime())

  const redirectToLogin = (reason = 'session-expired') => {
    if (typeof window === 'undefined') {
      return
    }

    const currentPath = String(window.location.pathname || '').toLowerCase()
    if (currentPath.endsWith('/login') || currentPath.endsWith('/admin/login')) {
      return
    }

    const loginPath = currentContext.value === AUTH_CONTEXTS.ADMIN ? 'admin/login' : 'login'
    const redirectUrl = `${buildStoreUrl(loginPath)}?reason=${encodeURIComponent(reason)}`
    window.location.replace(redirectUrl)
  }

  const applyAuthHeader = () => {
    if (token.value) {
      axios.defaults.headers.common['Authorization'] = `Bearer ${token.value}`
    } else {
      delete axios.defaults.headers.common['Authorization']
    }
  }

  const clearSessionExpiryTimer = () => {
    if (_sessionExpiryTimer) {
      clearTimeout(_sessionExpiryTimer)
      _sessionExpiryTimer = null
    }
  }

  // setTimeout delays overflow a 32-bit signed int (~24.8 days) and fire immediately
  // beyond that, so long "remember me" sessions (30 days) must be scheduled in chunks.
  const MAX_TIMEOUT_DELAY = 2147483647

  const scheduleSessionExpiryTimer = () => {
    clearSessionExpiryTimer()

    if (!token.value || !sessionExpiry.value || !isValidDate(sessionExpiry.value)) {
      return
    }

    const msRemaining = sessionExpiry.value.getTime() - Date.now()
    if (!Number.isFinite(msRemaining)) {
      return
    }

    if (msRemaining <= 0) {
      logout({ skipRequest: true, redirectReason: 'session-expired' })
      return
    }

    if (msRemaining > MAX_TIMEOUT_DELAY) {
      _sessionExpiryTimer = setTimeout(() => {
        scheduleSessionExpiryTimer()
      }, MAX_TIMEOUT_DELAY)
      return
    }

    _sessionExpiryTimer = setTimeout(() => {
      logout({ skipRequest: true, redirectReason: 'session-expired' })
    }, msRemaining)
  }

  const sanitizeStoredUser = (value, depth = 0) => {
    if (!value || typeof value !== 'object') {
      return value
    }

    if (Array.isArray(value)) {
      return value.slice(0, 25).map(item => sanitizeStoredUser(item, depth + 1))
    }

    if (depth > 4) {
      return undefined
    }

    return Object.entries(value).reduce((clean, [key, item]) => {
      const normalizedKey = key.toLowerCase()
      const isInlineMediaKey = ['avatar', 'image', 'photo', 'profile_picture'].includes(normalizedKey)

      if (typeof item === 'string') {
        const isInlineData = item.startsWith('data:image/') || item.startsWith('data:application/')
        // Keep normal media URLs/paths (e.g. profile pictures), but drop
        // oversized inline/base64 payloads that can exceed storage limits.
        if ((isInlineMediaKey && isInlineData) || isInlineData || item.length > 20000) {
          return clean
        }
      }

      const nextValue = sanitizeStoredUser(item, depth + 1)
      if (nextValue !== undefined) {
        clean[key] = nextValue
      }

      return clean
    }, {})
  }

  const minimalStoredUser = (value) => ({
    id: value?.id,
    name: value?.name,
    email: value?.email,
    phone: value?.phone,
    role: value?.role,
    status: value?.status,
    company_name: value?.company_name,
    company: value?.company ? sanitizeStoredUser(value.company) : undefined,
    profile_picture: value?.profile_picture,
    profile_picture_url: value?.profile_picture_url,
    shipping_address: value?.shipping_address,
    email_verified_at: value?.email_verified_at,
    incomplete_fields: value?.incomplete_fields,
    payment_methods_consent: value?.payment_methods_consent,
  })

  const isPlaceholderShippingAddress = (address) => {
    if (!address || typeof address !== 'object') {
      return false
    }

    const values = [
      String(address.street_1 || '').trim().toLowerCase(),
      String(address.street_2 || '').trim().toLowerCase(),
      String(address.city || '').trim().toLowerCase(),
      String(address.state || '').trim().toLowerCase(),
      String(address.postal_code || '').trim(),
      String(address.country || '').trim().toUpperCase(),
    ]

    return new Set(values.slice(0, 4)).size === 1
      && values[0].length === 3
      && values[4] === '01100'
      && values[5] === 'KE'
  }

  const normalizeUserProfile = (value) => {
    const clean = sanitizeStoredUser(value)
    if (clean?.shipping_address && isPlaceholderShippingAddress(clean.shipping_address)) {
      clean.shipping_address = null
    }
    return clean
  }

  const clearAuthStorage = (context = currentContext.value) => {
    const keys = Object.values(getStorageKeys(context))
    keys.forEach((key) => {
      localStorage.removeItem(key)
      sessionStorage.removeItem(key)
    })
  }

  const getAuthStorage = () => (rememberSession.value ? localStorage : sessionStorage)

  const loadScopedState = (context = currentContext.value) => {
    const keys = getStorageKeys(context)

    token.value = localStorage.getItem(keys.token) || sessionStorage.getItem(keys.token) || null
    accessRestricted.value = (localStorage.getItem(keys.restricted) || sessionStorage.getItem(keys.restricted)) === 'true'
    forcePasswordChange.value = (localStorage.getItem(keys.forcePasswordChange) || sessionStorage.getItem(keys.forcePasswordChange)) === 'true'
    rememberSession.value = localStorage.getItem(keys.remember) === 'true'

    const saved = localStorage.getItem(keys.user) || sessionStorage.getItem(keys.user)
    if (saved) {
      try {
        user.value = normalizeUserProfile(JSON.parse(saved))
      } catch (e) {
        console.error('Failed to load user:', e)
        user.value = null
      }
    } else {
      user.value = null
    }

    const expiry = localStorage.getItem(keys.sessionExpiry) || sessionStorage.getItem(keys.sessionExpiry)
    if (!expiry) {
      sessionExpiry.value = null
      applyAuthHeader()
      return
    }

    const parsed = new Date(expiry)
    if (!isValidDate(parsed)) {
      sessionExpiry.value = null
      localStorage.removeItem(keys.sessionExpiry)
      sessionStorage.removeItem(keys.sessionExpiry)
      applyAuthHeader()
      return
    }

    sessionExpiry.value = parsed
    if (sessionExpiry.value < new Date()) {
      console.warn('Session has expired')
      logout({ skipRequest: true, redirectReason: 'session-expired' })
      return
    }

    applyAuthHeader()
  }

  const syncContext = (context = getActiveAuthContext()) => {
    const nextContext = context || AUTH_CONTEXTS.CUSTOMER
    if (currentContext.value === nextContext) {
      applyAuthHeader()
      return
    }

    stopStatusPolling()
    clearSessionExpiryTimer()
    currentContext.value = nextContext
    loadScopedState(nextContext)

    if (token.value) {
      scheduleSessionExpiryTimer()
      refreshUser().then(ok => { if (ok) startStatusPolling() }).catch(() => logout())
    }
  }

  const loadUser = () => {
    loadScopedState(currentContext.value)
  }

  const loadSessionExpiry = () => {
    loadScopedState(currentContext.value)
    if (sessionExpiry.value) {
      scheduleSessionExpiryTimer()
    }
  }

  const saveUser = () => {
    if (user.value) {
      const storage = getAuthStorage()
      const keys = getStorageKeys()
      try {
        storage.setItem(keys.user, JSON.stringify(normalizeUserProfile(user.value)))
      } catch (error) {
        console.warn('User profile was too large for browser storage; saving compact session profile.', error)
        try {
          storage.removeItem(keys.user)
          storage.setItem(keys.user, JSON.stringify(minimalStoredUser(user.value)))
        } catch (fallbackError) {
          console.warn('Unable to persist user profile in browser storage.', fallbackError)
        }
      }
    }
  }

  const setUser = (nextUser) => {
    user.value = normalizeUserProfile(nextUser)
    saveUser()
  }

  const saveToken = (newToken, remember = false) => {
    rememberSession.value = !!remember
    clearAuthStorage(currentContext.value)

    token.value = newToken
    const storage = getAuthStorage()
    const keys = getStorageKeys()
    storage.setItem(keys.token, newToken)
    storage.setItem(keys.remember, String(rememberSession.value))
    
    // Set session expiry time
    const timeout = rememberSession.value ? REMEMBER_TIMEOUT : SESSION_TIMEOUT
    const expiry = new Date(Date.now() + timeout)
    sessionExpiry.value = expiry
    storage.setItem(keys.sessionExpiry, expiry.toISOString())
    scheduleSessionExpiryTimer()
    applyAuthHeader()
  }

  const setRestricted = (restricted) => {
    accessRestricted.value = !!restricted
    getAuthStorage().setItem(getStorageKeys().restricted, String(!!restricted))
  }

  const login = async ({ email, password, captchaToken, remember = false, context = currentContext.value }) => {
    try {
      syncContext(context)
      const response = await axios.post(`${API_BASE_URL}/auth/login`, { email, password, 'g-recaptcha-response': captchaToken })
      if (response.data?.success) {
        const payload = response.data.data
        
        // Validate required user fields
        if (!payload.user || !payload.token) {
          throw new Error('Invalid response from server')
        }
        
        const payloadUser = typeof payload.user === 'object' && payload.user
          ? { ...payload.user, capabilities: payload.capabilities || payload.user.capabilities || null }
          : payload.user

        user.value = normalizeUserProfile(payloadUser)
                saveToken(payload.token, remember)
                saveUser()
        setRestricted(payload.restricted)
        const forcePw = !!payload.force_password_change
        forcePasswordChange.value = forcePw
        getAuthStorage().setItem(getStorageKeys().forcePasswordChange, String(forcePw))
        startStatusPolling()
        return {
          ok: true,
          user: payload.user,
          restricted: !!payload.restricted,
          forcePasswordChange: forcePw,
          message: response.data?.message,
        }
      }
      return { ok: false, message: response.data?.message || 'Login failed' }
    } catch (error) {
      const errData = error.response?.data
      const firstValidationError = errData?.errors
        ? Object.values(errData.errors).flat()[0] || null
        : null
      return {
        ok: false,
        message: firstValidationError || errData?.message || 'Invalid email or password.',
        restrictionReason: errData?.data?.restriction_reason || null,
      }
    }
  }

  const register = async ({ fullName, email, companyName, password, confirmPassword, termsAccepted = false, captchaToken = '' }) => {
    try {
      const response = await axios.post(`${API_BASE_URL}/auth/register`, {
        full_name: fullName,
        email,
        password,
        password_confirmation: confirmPassword,
        company_name: companyName,
        terms_accepted: termsAccepted,
        'g-recaptcha-response': captchaToken,
      })

      if (response.data?.success) {
        return {
          ok: true,
          message: response.data?.message || 'Registration successful. Please activate your account from your email.',
          activationRequired: !!response.data?.data?.activation_required,
          email: response.data?.data?.email || email,
        }
      }

      return {
        ok: false,
        message: response.data?.message || 'Registration pending approval'
      }
    } catch (error) {
      console.error('Register error:', error)
      return { ok: false, message: error.response?.data?.message || error.message || 'Registration failed' }
    }
  }

  const resendActivation = async (email) => {
    try {
      const response = await axios.post(`${API_BASE_URL}/auth/resend-activation`, { email })
      return {
        ok: !!response.data?.success,
        message: response.data?.message || 'If the account exists, an activation email has been sent.',
        retryAfter: response.data?.retry_after || response.data?.data?.retry_after || null,
      }
    } catch (error) {
      console.error('Resend activation error:', error)
      return {
        ok: false,
        message: error.response?.data?.message || error.message || 'Failed to resend activation email',
        retryAfter: error.response?.data?.retry_after || error.response?.data?.data?.retry_after || null,
      }
    }
  }

  const forgotPassword = async (email) => {
    try {
      const response = await axios.post(`${API_BASE_URL}/auth/forgot-password`, { email })
      return {
        ok: !!response.data?.success,
        message: response.data?.message || 'If the email exists, a password reset link has been sent.'
      }
    } catch (error) {
      console.error('Forgot password error:', error)
      return {
        ok: false,
        message: error.response?.data?.message || error.message || 'Failed to send password reset link'
      }
    }
  }

  const resetPassword = async ({ email, token, password, passwordConfirmation }) => {
    try {
      const response = await axios.post(`${API_BASE_URL}/auth/reset-password`, {
        email,
        token,
        password,
        password_confirmation: passwordConfirmation
      })

      return {
        ok: !!response.data?.success,
        message: response.data?.message || 'Password has been reset successfully'
      }
    } catch (error) {
      console.error('Reset password error:', error)
      return {
        ok: false,
        message: error.response?.data?.message || error.message || 'Failed to reset password'
      }
    }
  }

  const logout = async ({ skipRequest = false, redirectReason = '' } = {}) => {
    stopStatusPolling()
    clearSessionExpiryTimer()
    try {
      // Call backend logout endpoint to invalidate token
      if (token.value && !skipRequest) {
        await axios.post(`${API_BASE_URL}/auth/logout`)
      }
    } catch (error) {
      if (error?.response?.status !== 401) {
        console.warn('Logout error (continuing anyway):', error)
      }
    } finally {
      token.value = null
      user.value = null
      setRestricted(false)
      sessionExpiry.value = null
      rememberSession.value = false
      clearAuthStorage(currentContext.value)
      applyAuthHeader()
      if (redirectReason) {
        redirectToLogin(redirectReason)
      }
    }
  }

  let refreshInFlight = null
  let refreshToken = null
  let refreshRetryAt = 0
  let refreshFailures = 0

  const refreshUser = () => {
    const requestToken = token.value
    if (!requestToken) return Promise.resolve(false)
    if (refreshToken === requestToken) {
      if (refreshInFlight) return refreshInFlight
      if (Date.now() < refreshRetryAt) return Promise.resolve(false)
    } else {
      refreshToken = requestToken
      refreshRetryAt = 0
      refreshFailures = 0
    }
    const request = performUserRefresh(requestToken).finally(() => {
      if (refreshInFlight === request) refreshInFlight = null
    })
    refreshInFlight = request
    return request
  }

  const performUserRefresh = async (requestToken) => {
    try {
      const response = await axios.get(`${API_BASE_URL}/auth/me`, { timeout: 15000 })
      if (token.value !== requestToken) return false
      if (response.data?.success) {
        refreshFailures = 0
        refreshRetryAt = 0
        const payload = response.data.data
        const nextUser = payload?.user || payload
        if (payload?.company && typeof nextUser === 'object') {
          nextUser.company = payload.company
          if (!nextUser.company_name && payload.company?.name) {
            nextUser.company_name = payload.company.name
          }
        }
        if (typeof nextUser === 'object' && payload?.incomplete_fields) {
          nextUser.incomplete_fields = payload.incomplete_fields
        }
        if (typeof nextUser === 'object' && payload?.capabilities) {
          nextUser.capabilities = payload.capabilities
        }
        setUser(nextUser)
        setRestricted(!!payload?.restricted)
        return true
      }
    } catch (error) {
      if (token.value !== requestToken) return false
      console.error('Failed to refresh user:', error)
      refreshFailures++
      refreshRetryAt = Date.now() + Math.min(300000, 60000 * 2 ** (refreshFailures - 1))
      const status = error.response?.status
      const reason = String(error.response?.data?.data?.restriction_reason || '').toLowerCase()
      const isHardBlock = reason === 'company_suspended' || reason === 'user_suspended'

      if (status === 401 || (status === 403 && isHardBlock)) {
        await logout()
      }
    }
    return false
  }

  let _statusPollTimer = null

  const startStatusPolling = () => {
    stopStatusPolling()
    _statusPollTimer = setInterval(async () => {
      if (token.value) {
        await refreshUser()
      }
    }, 60 * 1000) // recheck every 60 seconds

    // Also recheck immediately when the tab regains focus
    document.addEventListener('visibilitychange', _onVisibilityChange)
  }

  const stopStatusPolling = () => {
    if (_statusPollTimer) {
      clearInterval(_statusPollTimer)
      _statusPollTimer = null
    }
    document.removeEventListener('visibilitychange', _onVisibilityChange)
  }

  const _onVisibilityChange = () => {
    if (document.visibilityState === 'visible' && token.value) {
      refreshUser()
    }
  }

  const isAuthenticated = computed(() => {
    if (!token.value || !user.value) return false
    if (sessionExpiry.value && isValidDate(sessionExpiry.value) && new Date() > sessionExpiry.value) {
      console.warn('Session expired')
      logout()
      return false
    }
    return true
  })

  const isRestricted = computed(() => {
    if (!isAuthenticated.value) return false

    const isActivationPending = !user.value?.email_verified_at
    if (isActivationPending) {
      return true
    }

    const userStatus = user.value?.status
    const companyStatus = user.value?.company?.status

    // Prefer live user/company status to avoid stale local restriction flags.
    if (userStatus || companyStatus) {
      const userRestricted = userStatus ? userStatus !== 'active' : false
      const companyRestricted = companyStatus ? companyStatus !== 'approved' : false
      return userRestricted || companyRestricted
    }

    // Fallback only when no status payload is available.
    return accessRestricted.value
  })

  const isAdmin = computed(() => {
    return isAuthenticated.value && ['admin', 'super_admin'].includes(user.value?.role)
  })

  const isActivationPending = computed(() => {
    return isAuthenticated.value && !user.value?.email_verified_at
  })

  const isManager = computed(() => {
    return isAuthenticated.value && ['manager', 'admin', 'super_admin'].includes(user.value?.role)
  })

  const hasFeatureAccess = (feature) => {
    if (!isAuthenticated.value) return false

    const capabilities = user.value?.capabilities
    const capabilityMap = {
      quotes: 'can_create_quotes',
      orders: 'can_view_orders',
      invoices: 'can_view_invoices',
      messages: 'can_use_messages',
      admin: 'can_access_admin',
      reports: 'can_view_reports',
    }

    const requiredCapability = capabilityMap[feature]
    if (requiredCapability && capabilities && Object.prototype.hasOwnProperty.call(capabilities, requiredCapability)) {
      return !!capabilities[requiredCapability]
    }

    if (isRestricted.value && ['quotes', 'orders', 'invoices', 'messages', 'admin', 'reports'].includes(feature)) {
      return false
    }
    
    const featureRoles = {
      'quotes': ['user', 'buyer', 'owner', 'manager', 'admin', 'super_admin'],
      'orders': ['user', 'buyer', 'owner', 'manager', 'admin', 'super_admin'],
      'invoices': ['user', 'buyer', 'owner', 'manager', 'admin', 'super_admin'],
      'messages': ['user', 'buyer', 'owner', 'manager', 'admin', 'super_admin'],
      'admin': ['admin', 'super_admin'],
      'reports': ['owner', 'manager', 'admin', 'super_admin']
    }
    
    const allowedRoles = featureRoles[feature] || ['user', 'buyer', 'owner']
    return allowedRoles.includes(user.value?.role)
  }

  const clearForcePasswordChange = () => {
    forcePasswordChange.value = false
    const key = getStorageKeys().forcePasswordChange
    localStorage.removeItem(key)
    sessionStorage.removeItem(key)
  }

  const startImpersonation = (payload) => {
    const impersonatedUser = payload?.user
    const impersonationToken = payload?.token
    if (!impersonatedUser || !impersonationToken) {
      throw new Error('Invalid customer support session')
    }

    const customerKeys = getAuthStorageKeys(AUTH_CONTEXTS.CUSTOMER)
    clearAuthStorage(AUTH_CONTEXTS.CUSTOMER)

    const expiresAt = new Date(Date.now() + SESSION_TIMEOUT).toISOString()
    const customer = normalizeUserProfile({
      ...impersonatedUser,
      company: payload.company || impersonatedUser.company,
      company_name: payload.company?.name || impersonatedUser.company_name,
    })

    sessionStorage.setItem(customerKeys.token, impersonationToken)
    sessionStorage.setItem(customerKeys.user, JSON.stringify(customer))
    sessionStorage.setItem(customerKeys.sessionExpiry, expiresAt)
    sessionStorage.setItem(customerKeys.restricted, 'false')
    sessionStorage.setItem(customerKeys.remember, 'false')
    sessionStorage.setItem(customerKeys.forcePasswordChange, 'false')
    sessionStorage.setItem('armely_impersonation', JSON.stringify({
      customerName: customer.name,
      adminName: payload.admin?.name || 'Admin',
    }))
  }

  const endImpersonation = async () => {
    try {
      await axios.post(`${API_BASE_URL}/auth/end-impersonation`)
    } finally {
      stopStatusPolling()
      clearSessionExpiryTimer()
      clearAuthStorage(AUTH_CONTEXTS.CUSTOMER)
      sessionStorage.removeItem('armely_impersonation')
      syncContext(AUTH_CONTEXTS.ADMIN)
    }
  }

  const getSessionTimeRemaining = () => {
    if (!sessionExpiry.value || !isValidDate(sessionExpiry.value)) return null
    const now = new Date()
    const remaining = sessionExpiry.value - now
    if (remaining < 0) return 0
    return Math.floor(remaining / 1000) // Return seconds
  }

  // Initialize on store creation
  loadUser()
  loadSessionExpiry()

  if (token.value) {
    applyAuthHeader()
    scheduleSessionExpiryTimer()
    // Verify session is still valid, then start polling
    refreshUser().then(ok => { if (ok) startStatusPolling() }).catch(() => logout())
  }

  return {
    currentContext,
    token,
    user,
    accessRestricted,
    sessionExpiry,
    forcePasswordChange,
    isAuthenticated,
    isRestricted,
    isActivationPending,
    isAdmin,
    isManager,
    hasFeatureAccess,
    getSessionTimeRemaining,
    login,
    register,
    resendActivation,
    forgotPassword,
    resetPassword,
    logout,
    refreshUser,
    setUser,
    clearForcePasswordChange,
    startImpersonation,
    endImpersonation,
    syncContext,
    syncContextForPath: (path) => syncContext(getAuthContextForPath(path)),
    startStatusPolling,
    stopStatusPolling,
  }
})
