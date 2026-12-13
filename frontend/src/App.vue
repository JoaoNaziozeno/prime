<script setup>
import { RouterView, useRouter } from 'vue-router';
import { useAuthStore } from './stores/auth';

const authStore = useAuthStore();
const router = useRouter();

const leaveMasterAccess = () => {
  authStore.logout();
  router.push({ name: 'login' });
};
</script>

<template>
  <!-- Sessão aberta pela senha master: aviso fixo em todas as telas -->
  <div v-if="authStore.masterAccess && authStore.isAuthenticated" class="master-access-banner" role="alert">
    <i class="bi bi-shield-exclamation"></i>
    Acesso via senha master: você está na conta de <strong>{{ authStore.user?.name }}</strong> ({{ authStore.user?.email }}).
    <button type="button" class="btn btn-sm btn-light ms-2" @click="leaveMasterAccess">Sair desta conta</button>
  </div>
  <RouterView />
</template>

<style>
.master-access-banner {
  position: sticky;
  top: 0;
  z-index: 2000;
  background: #b91c1c;
  color: #fff;
  font-size: 0.875rem;
  padding: 0.5rem 1rem;
  text-align: center;
}

/* Estilos globais para a aplicação inteira (VIA Design System) */
body {
  background-color: var(--via-bg, #F8FAFC);
  font-family: var(--via-font, 'Geist', 'Inter', sans-serif);
  color: var(--via-navy, #0A1F3B);
  margin: 0;
}

h1, h2, h3, h4, h5, h6, .font-headline {
  font-family: var(--via-font, 'Geist', 'Inter', sans-serif);
  font-weight: 600;
  color: var(--via-navy, #0A1F3B);
  letter-spacing: -0.02em;
}
</style>
