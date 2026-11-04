<script setup>
import { ref } from 'vue';
import { useRouter } from 'vue-router';
import { useAuthStore } from '../stores/auth';

const router = useRouter();
const authStore = useAuthStore();

const email = ref('');
const password = ref('');
const loading = ref(false);
const errorMessage = ref('');

const handleLogin = async () => {
  if (!email.value || !password.value) {
    errorMessage.value = 'Por favor, preencha todos os campos.';
    return;
  }

  loading.value = true;
  errorMessage.value = '';

  try {
    await authStore.login(email.value, password.value);
    // Redireciona para o dashboard após o login bem-sucedido
    router.push({ name: 'dashboard' });
  } catch (error) {
    // Trata os erros de validação e credenciais retornados pela API Laravel
    errorMessage.value = error.response?.data?.message || 'Ocorreu um erro ao tentar fazer login. Tente novamente.';
  } finally {
    loading.value = false;
  }
};
</script>

<template>
  <div class="login-page d-flex align-items-center justify-content-center min-vh-100 p-3">
    <!-- Luzes atmosféricas de fundo (Estilo Viver de IA) -->
    <div class="bg-mesh-glow"></div>

    <div class="container position-relative z-1" style="max-width: 440px;">
      <div class="via-card p-4 p-md-5 shadow-lg border">
        <!-- Cabeçalho do Login -->
        <div class="text-center mb-4 d-flex flex-column align-items-center">
          <div class="via-logo-box text-white d-flex align-items-center justify-content-center rounded-circle mb-3 shadow-sm">
            <i class="bi bi-cpu fs-4 text-white"></i>
          </div>
          <h3 class="fw-bold font-headline mb-1" style="color: var(--via-navy); letter-spacing: -0.02em;">PRIME ERP</h3>
          <p class="text-muted small">Entre com suas credenciais de acesso</p>
        </div>

        <!-- Alerta de Erro -->
        <div v-if="errorMessage" class="alert via-alert-danger alert-dismissible fade show small" role="alert">
          <i class="bi bi-exclamation-circle me-1"></i>
          {{ errorMessage }}
        </div>

        <!-- Formulário -->
        <form @submit.prevent="handleLogin">
          <!-- E-mail -->
          <div class="mb-3">
            <label for="email" class="form-label small fw-semibold text-muted">E-mail Corporativo</label>
            <div class="input-group">
              <span class="input-group-text bg-white border-end-0 text-muted">
                <i class="bi bi-envelope"></i>
              </span>
              <input
                v-model="email"
                type="email"
                id="email"
                class="form-control border-start-0 ps-0"
                placeholder="nome@oficina.com.br"
                required
                :disabled="loading"
              />
            </div>
          </div>

          <!-- Senha -->
          <div class="mb-4">
            <label for="password" class="form-label small fw-semibold text-muted">Senha</label>
            <div class="input-group">
              <span class="input-group-text bg-white border-end-0 text-muted">
                <i class="bi bi-lock"></i>
              </span>
              <input
                v-model="password"
                type="password"
                id="password"
                class="form-control border-start-0 ps-0"
                placeholder="••••••••"
                required
                :disabled="loading"
              />
            </div>
          </div>

          <!-- Botão Conectar com Efeito Shimmer e Clique Tátil VIA -->
          <button
            type="submit"
            class="via-btn via-btn--primary w-100 py-2.5 fw-semibold shadow-sm"
            :disabled="loading"
          >
            <span v-if="loading" class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>
            {{ loading ? 'Conectando...' : 'Entrar no Sistema' }}
          </button>
        </form>

        <div class="text-center mt-4 pt-3 border-top">
          <small class="text-muted" style="font-size: 0.75rem;">
            PRIME ERP © 2026 • Tecnologia de Alta Performance
          </small>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.login-page {
  position: relative;
  background-color: #0A1F3B;
  background-image: 
    radial-gradient(ellipse 60% 70% at 12% 0%, rgba(46, 76, 118, 0.45) 0%, transparent 60%),
    radial-gradient(ellipse 50% 60% at 95% 8%, rgba(30, 58, 95, 0.4) 0%, transparent 60%),
    linear-gradient(135deg, #0A1F3B 0%, #02162A 100%);
  overflow: hidden;
}

.via-logo-box {
  width: 52px;
  height: 52px;
  background: linear-gradient(180deg, #1E3A5F 0%, #0A1F3B 100%);
  border: 1px solid rgba(255, 255, 255, 0.2);
  box-shadow: 0 4px 16px -2px rgba(10, 31, 59, 0.6);
}

.via-alert-danger {
  background-color: rgba(225, 29, 72, 0.08);
  border: 1px solid rgba(225, 29, 72, 0.2);
  color: #9f1239;
  border-radius: var(--via-radius-md);
}
</style>
