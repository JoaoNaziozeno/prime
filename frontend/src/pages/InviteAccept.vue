<template>
  <div class="min-h-screen bg-slate-50 flex items-center justify-center p-4">
    <div class="w-full max-w-md bg-white rounded-2xl shadow-lg border border-slate-200 overflow-hidden">
      <div class="bg-blue-600 text-white px-6 py-5">
        <p class="text-xs uppercase tracking-wider text-blue-100">
          {{ invite?.company_name || 'Prime Oficina' }}
        </p>
        <h1 class="text-xl font-bold mt-1">Convite para acessar o sistema</h1>
      </div>

      <!-- Loading -->
      <div v-if="loading" class="p-8 text-center text-slate-500">
        Validando seu convite...
      </div>

      <!-- Error / Expired / Reused -->
      <div v-else-if="errorMessage" class="p-8 text-center space-y-4">
        <div class="w-12 h-12 rounded-full bg-red-100 text-red-600 flex items-center justify-center mx-auto font-bold text-xl">
          !
        </div>
        <p class="text-slate-700 font-medium">{{ errorMessage }}</p>
        <p class="text-xs text-slate-500">
          Peça ao responsável da oficina para gerar um novo link na tela <strong>Equipe</strong>.
        </p>
      </div>

      <!-- Success -->
      <div v-else-if="accepted" class="p-8 text-center space-y-4">
        <div class="w-12 h-12 rounded-full bg-emerald-100 text-emerald-700 flex items-center justify-center mx-auto font-bold text-xl">
          ✓
        </div>
        <h2 class="text-lg font-bold text-slate-900">Senha criada com sucesso!</h2>
        <p class="text-sm text-slate-600">
          Sua conta (<strong>{{ invite?.email }}</strong>) está ativa. Agora você já pode entrar no sistema.
        </p>
        <router-link
          to="/login"
          class="inline-block w-full py-3 bg-blue-600 hover:bg-blue-700 text-white font-semibold rounded-lg transition"
        >
          Ir para o Login
        </router-link>
      </div>

      <!-- Form -->
      <form v-else-if="invite" @submit.prevent="submitPassword" class="p-6 space-y-5">
        <div class="bg-slate-50 border border-slate-200 rounded-xl p-4 space-y-1 text-sm">
          <p class="text-slate-500">Olá, <strong class="text-slate-900">{{ invite.display_name || invite.name }}</strong>!</p>
          <p class="text-slate-600">E-mail de acesso: <strong class="text-slate-800">{{ invite.email }}</strong></p>
          <p class="text-slate-600">Perfil: <span class="px-2 py-0.5 text-xs font-semibold rounded-full bg-blue-100 text-blue-700">{{ invite.profile }}</span></p>
        </div>

        <div v-if="formError" class="p-3 rounded-lg bg-red-50 border border-red-200 text-sm text-red-700">
          {{ formError }}
        </div>

        <div>
          <label class="block text-sm font-medium text-slate-700 mb-1">Crie sua senha *</label>
          <input
            v-model="password"
            type="password"
            required
            minlength="8"
            placeholder="Mínimo de 8 caracteres"
            class="w-full px-3.5 py-2.5 border border-slate-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500 text-sm"
          />
        </div>

        <div>
          <label class="block text-sm font-medium text-slate-700 mb-1">Confirme sua senha *</label>
          <input
            v-model="passwordConfirmation"
            type="password"
            required
            minlength="8"
            placeholder="Digite a senha novamente"
            class="w-full px-3.5 py-2.5 border border-slate-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500 text-sm"
          />
        </div>

        <button
          type="submit"
          :disabled="submitting"
          class="w-full py-3 bg-blue-600 hover:bg-blue-700 text-white font-semibold rounded-lg transition disabled:opacity-50"
        >
          {{ submitting ? 'Salvando...' : 'Ativar minha conta' }}
        </button>
      </form>
    </div>
  </div>
</template>

<script setup>
import { ref, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import { publicInviteService } from '@/services/publicInviteService'

const route = useRoute()
const tenantId = route.params.tenant || route.params.tenantId
const token = route.params.token

const invite = ref(null)
const loading = ref(true)
const errorMessage = ref('')
const formError = ref('')
const password = ref('')
const passwordConfirmation = ref('')
const submitting = ref(false)
const accepted = ref(false)

onMounted(async () => {
  try {
    const { data } = await publicInviteService.getInvite(tenantId, token)
    invite.value = data.data || data
  } catch (err) {
    errorMessage.value =
      err.response?.data?.message || 'Link de convite inválido, expirado ou já utilizado.'
  } finally {
    loading.value = false
  }
})

const submitPassword = async () => {
  formError.value = ''

  if (password.value.length < 8) {
    formError.value = 'A senha deve ter pelo menos 8 caracteres.'
    return
  }

  if (password.value !== passwordConfirmation.value) {
    formError.value = 'A confirmação de senha não confere.'
    return
  }

  submitting.value = true
  try {
    await publicInviteService.acceptInvite(tenantId, token, {
      password: password.value,
      password_confirmation: passwordConfirmation.value,
    })
    accepted.value = true
  } catch (err) {
    const errors = err.response?.data?.errors
    if (errors) {
      formError.value = Object.values(errors).flat().join(' ')
    } else {
      formError.value = err.response?.data?.message || 'Não foi possível criar a senha.'
    }
  } finally {
    submitting.value = false
  }
}
</script>
