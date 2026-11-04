<script setup>
import { RouterView } from 'vue-router';
</script>

<template>
  <RouterView />
</template>

<style>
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
