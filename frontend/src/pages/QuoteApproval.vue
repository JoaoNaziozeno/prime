<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import publicQuoteService from '../services/publicQuoteService';
import { formatCurrency } from '../services/orderService';

const route = useRoute();
const tenant = String(route.params.tenant || '');
const token = String(route.params.token || '');

const quote = ref(null);
const loading = ref(true);
const submitting = ref(false);
const loadError = ref(''); // link inválido / expirado
const actionError = ref('');
const result = ref(null); // 'approved' | 'rejected'
const showReject = ref(false);
const rejectReason = ref('');

const items = computed(() => [...(quote.value?.services || []), ...(quote.value?.products || [])]);
const isPending = computed(() => quote.value?.status === 'pending_approval');
const alreadyApproved = computed(() => quote.value && ['approved', 'in_progress', 'on_hold', 'completed'].includes(quote.value.status));

const fetchQuote = async () => {
  try {
    const response = await publicQuoteService.get(tenant, token);
    quote.value = response.data;
  } catch (err) {
    loadError.value = err.response?.status === 410
      ? 'Este link expirou. Peça um novo orçamento à oficina.'
      : 'Orçamento não encontrado. Confira se o link está completo ou peça um novo à oficina.';
  } finally {
    loading.value = false;
  }
};

const respond = async (action) => {
  submitting.value = true;
  actionError.value = '';
  try {
    if (action === 'approve') {
      await publicQuoteService.approve(tenant, token);
      result.value = 'approved';
    } else {
      await publicQuoteService.reject(tenant, token, rejectReason.value.trim() || null);
      result.value = 'rejected';
    }
  } catch (err) {
    actionError.value = err.response?.data?.error || 'Não foi possível registrar sua resposta. Tente novamente.';
    if (err.response?.status === 409) await fetchQuote();
  } finally {
    submitting.value = false;
  }
};

onMounted(fetchQuote);
</script>

<template>
  <div class="quote-page min-vh-100 py-4 px-3">
    <div class="quote-container mx-auto">
      <div v-if="loading" class="text-center py-5">
        <div class="spinner-border text-primary" role="status"></div>
        <p class="text-muted small mt-2">Carregando orçamento...</p>
      </div>

      <div v-else-if="loadError" class="card border-0 shadow-sm rounded-xl text-center p-4">
        <i class="bi bi-link-45deg display-5 text-muted"></i>
        <h1 class="h5 fw-bold mt-2">Link indisponível</h1>
        <p class="text-muted mb-0">{{ loadError }}</p>
      </div>

      <!-- Resposta registrada -->
      <div v-else-if="result" class="card border-0 shadow-sm rounded-xl text-center p-4">
        <template v-if="result === 'approved'">
          <i class="bi bi-check-circle-fill display-4 text-success"></i>
          <h1 class="h4 fw-bold mt-2">Orçamento aprovado!</h1>
          <p class="text-muted mb-0">A {{ quote.workshop || 'oficina' }} já foi avisada e vai iniciar o serviço. Obrigado!</p>
        </template>
        <template v-else>
          <i class="bi bi-chat-square-text display-4 text-secondary"></i>
          <h1 class="h4 fw-bold mt-2">Resposta enviada</h1>
          <p class="text-muted mb-0">A {{ quote.workshop || 'oficina' }} recebeu sua recusa e deve entrar em contato para ajustar o orçamento.</p>
        </template>
      </div>

      <template v-else-if="quote">
        <!-- Cabeçalho -->
        <div class="text-center mb-3">
          <div class="text-muted small text-uppercase fw-semibold">{{ quote.workshop }}</div>
          <h1 class="h4 fw-bold mb-0">Orçamento {{ quote.reference_number }}</h1>
        </div>

        <div class="card border-0 shadow-sm rounded-xl mb-3">
          <div class="card-body">
            <p class="mb-2">Olá{{ quote.customer_name ? `, ${quote.customer_name.split(' ')[0]}` : '' }}! Confira o orçamento abaixo.</p>
            <div v-if="quote.vehicle" class="d-flex align-items-center gap-2 mb-2">
              <span class="badge bg-light text-dark border font-monospace fs-6">{{ quote.vehicle.plate }}</span>
              <span class="small text-muted">{{ quote.vehicle.brand }} {{ quote.vehicle.model }} {{ quote.vehicle.year }}</span>
            </div>
            <div v-if="quote.description" class="small">
              <span class="text-muted">Relato:</span> {{ quote.description }}
            </div>
          </div>
        </div>

        <!-- Itens -->
        <div class="card border-0 shadow-sm rounded-xl mb-3">
          <ul class="list-group list-group-flush rounded-xl">
            <li v-for="(item, index) in items" :key="index" class="list-group-item d-flex justify-content-between align-items-start py-3">
              <div class="me-3">
                <div class="fw-semibold">{{ item.description }}</div>
                <small class="text-muted">{{ item.quantity }} × {{ formatCurrency(item.unit_price) }}</small>
              </div>
              <span class="fw-semibold text-nowrap">{{ formatCurrency(item.total_price) }}</span>
            </li>
            <li class="list-group-item d-flex justify-content-between align-items-center py-3 bg-light">
              <span class="fw-bold">Total</span>
              <span class="fs-4 fw-bold">{{ formatCurrency(quote.total) }}</span>
            </li>
          </ul>
        </div>

        <div v-if="actionError" class="alert alert-danger small">{{ actionError }}</div>

        <!-- Ações -->
        <template v-if="isPending">
          <div v-if="!showReject" class="d-grid gap-2">
            <button class="btn btn-success btn-lg fw-semibold rounded-lg" :disabled="submitting" @click="respond('approve')">
              <span v-if="submitting" class="spinner-border spinner-border-sm me-2"></span>
              <i v-else class="bi bi-check-lg me-1"></i> Aprovar orçamento
            </button>
            <button class="btn btn-outline-secondary fw-semibold rounded-lg" :disabled="submitting" @click="showReject = true">
              Recusar
            </button>
          </div>

          <div v-else class="card border-0 shadow-sm rounded-xl">
            <div class="card-body">
              <label class="form-label fw-semibold small">Quer contar o motivo? (opcional)</label>
              <textarea v-model="rejectReason" rows="3" maxlength="1000" class="form-control rounded-lg mb-3" placeholder="Ex.: achei caro, vou fazer só a troca de óleo..."></textarea>
              <div class="d-flex gap-2">
                <button class="btn btn-outline-secondary rounded-lg flex-fill" :disabled="submitting" @click="showReject = false">Voltar</button>
                <button class="btn btn-danger rounded-lg fw-semibold flex-fill" :disabled="submitting" @click="respond('reject')">
                  <span v-if="submitting" class="spinner-border spinner-border-sm me-1"></span>
                  Confirmar recusa
                </button>
              </div>
            </div>
          </div>

          <p v-if="quote.expires_at" class="text-center text-muted small mt-3">
            Orçamento válido até {{ new Date(quote.expires_at).toLocaleDateString('pt-BR') }}.
          </p>
        </template>

        <div v-else-if="alreadyApproved" class="alert alert-success rounded-xl text-center">
          <i class="bi bi-check-circle me-1"></i>
          Orçamento aprovado<span v-if="quote.approved_at"> em {{ new Date(quote.approved_at).toLocaleString('pt-BR') }}</span>.
        </div>

        <div v-else class="alert alert-secondary rounded-xl text-center">
          Este orçamento não está mais disponível para resposta.
        </div>
      </template>
    </div>
  </div>
</template>

<style scoped>
.quote-page { background-color: #f1f5f9; }
.quote-container { max-width: 520px; }
.rounded-xl { border-radius: 12px; }
.rounded-lg { border-radius: 8px; }
</style>
