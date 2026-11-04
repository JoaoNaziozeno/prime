<script setup>
import { ref, onMounted, computed } from 'vue';
import { useAuthStore } from '../stores/auth';
import { useCashStore } from '../stores/cash';
import cashService from '../services/cashService';
import Sidebar from '../components/Sidebar.vue';

const authStore = useAuthStore();
const cashStore = useCashStore();

// Controle de Abas: 'session' | 'central' | 'transfers'
const activeTab = ref('session');

// Estados de carregamento e mensagens
const loading = ref(false);
const successMessage = ref('');
const errorMessage = ref('');

// Modais
const showOpenSessionModal = ref(false);
const showReceiveOsModal = ref(false);
const showBleedModal = ref(false);
const showBlindCloseModal = ref(false);
const showPettyExpenseModal = ref(false);
const showSupplyModal = ref(false);
const showNewRegisterModal = ref(false);
const showRejectModal = ref(false);

// Dados para formulários
const openForm = ref({
  cash_register_id: '',
  opening_balance: 0,
});

const bleedForm = ref({
  amount: 0,
  notes: '',
});

const pettyExpenseForm = ref({
  amount: 0,
  description: '',
  receipt_number: '',
});

const supplyForm = ref({
  amount: 0,
  description: '',
});

const newRegisterForm = ref({
  name: '',
  type: 'user_station',
  is_central: false,
  max_cash_limit: 2000,
});

// Formulário de Fechamento Cego com Denominações
const blindCloseNotes = ref('');
const denominations = ref([
  { denomination: 200, label: 'R$ 200,00', quantity: 0 },
  { denomination: 100, label: 'R$ 100,00', quantity: 0 },
  { denomination: 50,  label: 'R$ 50,00',  quantity: 0 },
  { denomination: 20,  label: 'R$ 20,00',  quantity: 0 },
  { denomination: 10,  label: 'R$ 10,00',  quantity: 0 },
  { denomination: 5,   label: 'R$ 5,00',   quantity: 0 },
  { denomination: 2,   label: 'R$ 2,00',   quantity: 0 },
  { denomination: 1,   label: 'R$ 1,00 (Moeda)', quantity: 0 },
  { denomination: 0.50, label: 'R$ 0,50 (Moeda)', quantity: 0 },
  { denomination: 0.25, label: 'R$ 0,25 (Moeda)', quantity: 0 },
  { denomination: 0.10, label: 'R$ 0,10 (Moeda)', quantity: 0 },
  { denomination: 0.05, label: 'R$ 0,05 (Moeda)', quantity: 0 },
]);

const calculatedReportedBalance = computed(() => {
  return denominations.value.reduce((acc, item) => {
    return acc + (item.denomination * (parseInt(item.quantity) || 0));
  }, 0);
});

// Modal de Recebimento de O.S com Split
const ordersList = ref([]);
const paymentMethodsList = ref([
  { id: 'dinheiro', name: 'Dinheiro em Espécie', code: 'cash' },
  { id: 'pix', name: 'PIX (Chave / QR Code)', code: 'pix' },
  { id: 'cartao_credito', name: 'Cartão de Crédito (POS)', code: 'credit_card' },
  { id: 'cartao_debito', name: 'Cartão de Débito (POS)', code: 'debit_card' },
  { id: 'boleto', name: 'Boleto / A Prazo', code: 'bank_slip' },
]);

const receiveOsForm = ref({
  order_id: '',
  selectedOrder: null,
  splits: [
    { payment_method_id: '', amount: 0, metadata: { nsu: '', card_brand: '' } }
  ]
});

// Modal de Rejeição de Transferência
const rejectingTransferId = ref(null);
const rejectionReason = ref('');

// Transferências Gerais
const transfersList = ref([]);
const filterTransferStatus = ref('');

// Helpers de Notificação
const showSuccess = (msg) => {
  successMessage.value = msg;
  errorMessage.value = '';
  setTimeout(() => { successMessage.value = ''; }, 5000);
};

const showError = (msg) => {
  errorMessage.value = msg;
  successMessage.value = '';
  setTimeout(() => { errorMessage.value = ''; }, 6000);
};

// Formatação Monetária
const formatCurrency = (val) => {
  const num = parseFloat(val) || 0;
  return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(num);
};

const formatDateTime = (dateStr) => {
  if (!dateStr) return '-';
  const d = new Date(dateStr);
  return d.toLocaleString('pt-BR', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
};

// Ações do Ciclo de Vida
onMounted(async () => {
  loading.value = true;
  try {
    await Promise.all([
      cashStore.fetchRegisters(),
      cashStore.fetchCurrentSession(),
      cashStore.fetchCentralSession(),
      loadTransfers(),
      loadPaymentMethods(),
      loadPendingOrders(),
    ]);

    // Seleciona o primeiro caixa de usuário disponível por padrão
    const userRegs = cashStore.registers.filter(r => !r.is_central && r.is_active);
    if (userRegs.length > 0) {
      openForm.value.cash_register_id = userRegs[0].id;
    }
  } catch (err) {
    console.error('Erro na carga inicial:', err);
  } finally {
    loading.value = false;
  }
});

const loadTransfers = async () => {
  try {
    const params = {};
    if (filterTransferStatus.value) {
      params.status = filterTransferStatus.value;
    }
    const res = await cashService.getTransfers(params);
    transfersList.value = res.data.data || res.data || [];
  } catch (err) {
    console.error('Erro ao buscar transferências:', err);
  }
};

const loadPaymentMethods = async () => {
  try {
    const res = await cashService.getPaymentMethods();
    if (res.data && res.data.length > 0) {
      paymentMethodsList.value = res.data;
    }
  } catch (err) {
    // Mantém métodos padrão caso endpoint não retorne
  }
};

const loadPendingOrders = async () => {
  try {
    const res = await cashService.getPendingOrders();
    ordersList.value = res.data?.data || res.data || [];
  } catch (err) {
    console.error('Erro ao buscar O.S:', err);
  }
};

// --- Handlers de Ação ---

// 1. Abrir Caixa
const handleOpenSession = async () => {
  if (!openForm.value.cash_register_id) {
    showError('Selecione um ponto de atendimento.');
    return;
  }
  loading.value = true;
  try {
    await cashStore.openSession(openForm.value.cash_register_id, openForm.value.opening_balance);
    showOpenSessionModal.value = false;
    showSuccess('Caixa aberto com sucesso. Bom turno!');
  } catch (err) {
    showError(err.response?.data?.error || err.message);
  } finally {
    loading.value = false;
  }
};

// 2. Sangria para o Caixa Central
const handleRequestBleed = async () => {
  const amt = parseFloat(bleedForm.value.amount);
  if (!amt || amt <= 0) {
    showError('Informe um valor válido para a sangria.');
    return;
  }
  loading.value = true;
  try {
    const res = await cashStore.requestBleedToCentral(amt, bleedForm.value.notes);
    showBleedModal.value = false;
    bleedForm.value.amount = 0;
    bleedForm.value.notes = '';
    showSuccess(`Sangria de ${formatCurrency(amt)} solicitada sob protocolo ${res.transfer?.protocol_number}. Entregue o malote ao Administrador.`);
    await loadTransfers();
  } catch (err) {
    showError(err.response?.data?.error || err.message);
  } finally {
    loading.value = false;
  }
};

// 3. Fechamento Cego
const handleBlindClose = async () => {
  const reportedTotal = calculatedReportedBalance.value;
  loading.value = true;
  try {
    const res = await cashStore.closeSession(
      cashStore.currentSession.id,
      reportedTotal,
      denominations.value,
      blindCloseNotes.value
    );
    showBlindCloseModal.value = false;
    
    // Reseta contadores
    denominations.value.forEach(d => { d.quantity = 0; });
    blindCloseNotes.value = '';

    const diff = parseFloat(res.difference) || 0;
    if (diff === 0) {
      showSuccess('Caixa fechado com sucesso! Saldo apurado 100% conferido.');
    } else if (diff > 0) {
      showSuccess(`Caixa fechado. Houve sobra de caixa de ${formatCurrency(diff)}.`);
    } else {
      showError(`Caixa fechado. Houve falta de caixa de ${formatCurrency(Math.abs(diff))}. Comunique a gerência.`);
    }
  } catch (err) {
    showError(err.response?.data?.error || err.message);
  } finally {
    loading.value = false;
  }
};

// 4. Receber O.S com Split
const onSelectOrder = () => {
  const order = ordersList.value.find(o => o.id === receiveOsForm.value.order_id);
  receiveOsForm.value.selectedOrder = order;
  if (order) {
    const total = parseFloat(order.approved_amount || order.estimated_cost || 0);
    receiveOsForm.value.splits = [
      { payment_method_id: paymentMethodsList.value[0]?.id || '', amount: total, metadata: {} }
    ];
  }
};

const addSplitRow = () => {
  receiveOsForm.value.splits.push({
    payment_method_id: paymentMethodsList.value[0]?.id || '',
    amount: 0,
    metadata: {}
  });
};

const removeSplitRow = (idx) => {
  if (receiveOsForm.value.splits.length > 1) {
    receiveOsForm.value.splits.splice(idx, 1);
  }
};

const handleReceiveOs = async () => {
  if (!receiveOsForm.value.order_id) {
    showError('Selecione uma Ordem de Serviço.');
    return;
  }
  loading.value = true;
  try {
    await cashStore.receiveOrderPayment(receiveOsForm.value.order_id, receiveOsForm.value.splits);
    showReceiveOsModal.value = false;
    showSuccess('Recebimento de O.S registrado com sucesso!');
    await cashStore.fetchCurrentSession();
    await loadPendingOrders();
  } catch (err) {
    showError(err.response?.data?.error || err.message);
  } finally {
    loading.value = false;
  }
};

// 5. Despesa Miúda
const handlePettyExpense = async () => {
  loading.value = true;
  try {
    await cashService.registerPettyExpense(
      cashStore.currentSession.id,
      pettyExpenseForm.value.amount,
      pettyExpenseForm.value.description,
      pettyExpenseForm.value.receipt_number
    );
    showPettyExpenseModal.value = false;
    pettyExpenseForm.value.amount = 0;
    pettyExpenseForm.value.description = '';
    pettyExpenseForm.value.receipt_number = '';
    showSuccess('Despesa de balcão lançada com sucesso.');
    await cashStore.fetchCurrentSession();
  } catch (err) {
    showError(err.response?.data?.error || err.message);
  } finally {
    loading.value = false;
  }
};

// 6. Aceite de Sangria pelo ADM
const handleAcceptTransfer = async (transferId) => {
  loading.value = true;
  try {
    await cashStore.acceptTransfer(transferId, 'Conferido fisicamente e aceito');
    showSuccess('Transferência confirmada! Valores creditados no Caixa Central.');
    await loadTransfers();
  } catch (err) {
    showError(err.response?.data?.error || err.message);
  } finally {
    loading.value = false;
  }
};

// 7. Recusa de Sangria pelo ADM
const openRejectModal = (transferId) => {
  rejectingTransferId.value = transferId;
  rejectionReason.value = '';
  showRejectModal.value = true;
};

const handleConfirmReject = async () => {
  if (!rejectionReason.value) {
    showError('Informe o motivo da divergência / recusa.');
    return;
  }
  loading.value = true;
  try {
    await cashStore.rejectTransfer(rejectingTransferId.value, rejectionReason.value);
    showRejectModal.value = false;
    showSuccess('Transferência contestada e devolvida ao operador.');
    await loadTransfers();
  } catch (err) {
    showError(err.response?.data?.error || err.message);
  } finally {
    loading.value = false;
  }
};

// 8. Cadastrar Novo Ponto de Caixa
const handleCreateRegister = async () => {
  loading.value = true;
  try {
    await cashService.createRegister(newRegisterForm.value);
    showNewRegisterModal.value = false;
    newRegisterForm.value.name = '';
    showSuccess('Novo ponto de caixa cadastrado com sucesso!');
    await cashStore.fetchRegisters();
  } catch (err) {
    showError(err.response?.data?.error || err.message);
  } finally {
    loading.value = false;
  }
};
</script>

<template>
  <div class="d-flex min-vh-100 app-bg">
    <!-- Sidebar Modular (fixa na esquerda: 260px) -->
    <Sidebar />

    <!-- Área de Conteúdo Principal (compensando a largura da sidebar) -->
    <div class="flex-grow-1 min-vh-100 p-4" style="margin-left: 260px;">
      
      <!-- Top Alert Messages Sóbrios -->
      <div v-if="successMessage" class="alert via-alert-success alert-dismissible fade show mb-3 d-flex align-items-center gap-2" role="alert">
        <i class="bi bi-check2-circle fs-5 text-emerald-700"></i>
        <span class="small fw-medium">{{ successMessage }}</span>
        <button type="button" class="btn-close ms-auto" @click="successMessage = ''"></button>
      </div>

      <div v-if="errorMessage" class="alert via-alert-danger alert-dismissible fade show mb-3 d-flex align-items-center gap-2" role="alert">
        <i class="bi bi-exclamation-circle fs-5 text-rose-700"></i>
        <span class="small fw-medium">{{ errorMessage }}</span>
        <button type="button" class="btn-close ms-auto" @click="errorMessage = ''"></button>
      </div>

      <!-- Alerta Amigável e Sóbrio de Teto de Gaveta -->
      <div v-if="cashStore.isOverDrawerLimit" class="via-warning-box p-3 mb-4 rounded-xl d-flex align-items-center justify-content-between gap-3 shadow-xs">
        <div class="d-flex align-items-center gap-3">
          <div class="via-warning-icon d-flex align-items-center justify-content-center rounded-circle">
            <i class="bi bi-shield-lock text-slate-800 fs-5"></i>
          </div>
          <div>
            <h6 class="mb-0 fw-bold font-headline" style="color: var(--via-navy);">Recomendação de Segurança: Teto de Gaveta Atingido</h6>
            <p class="mb-0 text-muted small">
              O saldo em dinheiro nesta gaveta é de <strong>{{ formatCurrency(cashStore.currentCashBalance) }}</strong> 
              ({{ cashStore.drawerLimitUsage }}% do limite configurado). Recomendamos emitir uma sangria ao cofre central.
            </p>
          </div>
        </div>
        <button @click="showBleedModal = true" class="via-btn via-btn--primary via-btn--sm flex-shrink-0">
          <i class="bi bi-arrow-up-right me-1"></i> Fazer Sangria
        </button>
      </div>

      <!-- Topbar / Cabeçalho da Página -->
      <header class="d-flex flex-wrap justify-content-between align-items-center pb-3 mb-4 border-bottom gap-3">
        <div>
          <span class="text-muted small fw-bold text-uppercase tracking-wider">Financeiro & Tesouraria</span>
          <h1 class="h3 fw-bold mb-0 font-headline" style="color: var(--via-navy);">Gestão de Caixas</h1>
        </div>

        <!-- Navegação em Abas no Estilo Floating Pill VIA -->
        <div class="d-flex align-items-center gap-2">
          <div class="via-tab-container">
            <button
              @click="activeTab = 'session'"
              :class="['via-tab-btn', activeTab === 'session' ? 'active' : '']"
            >
              <i class="bi bi-wallet2"></i> Minha Sessão
            </button>
            <button
              @click="activeTab = 'central'"
              :class="['via-tab-btn', activeTab === 'central' ? 'active' : '']"
            >
              <i class="bi bi-bank"></i> Caixa Central
              <span v-if="cashStore.pendingTransfersToCentral.length > 0" class="via-badge via-badge--warning ms-1" style="font-size: 0.65rem; padding: 1px 6px;">
                {{ cashStore.pendingTransfersToCentral.length }}
              </span>
            </button>
            <button
              @click="activeTab = 'transfers'; loadTransfers();"
              :class="['via-tab-btn', activeTab === 'transfers' ? 'active' : '']"
            >
              <i class="bi bi-arrow-left-right"></i> Extrato de Sangrias
            </button>
          </div>
        </div>
      </header>

      <!-- ================= ABA 1: MINHA SESSÃO / OPERADOR ================= -->
      <section v-if="activeTab === 'session'">
        <!-- Caso 1: Caixa Fechado -->
        <div v-if="!cashStore.isSessionOpen" class="via-card text-center py-5 px-4 mb-4">
          <div class="empty-icon-box mx-auto mb-3 rounded-circle d-flex align-items-center justify-content-center">
            <i class="bi bi-lock text-slate-500 fs-2"></i>
          </div>
          <h4 class="fw-bold font-headline mb-1" style="color: var(--via-navy);">Caixa Fechado</h4>
          <p class="text-muted mx-auto mb-4 small max-width-md">
            Abra seu turno informando o ponto de atendimento e o valor do fundo de troco inicial para receber pagamentos de Ordens de Serviço.
          </p>
          <div>
            <button @click="showOpenSessionModal = true" class="via-btn via-btn--primary">
              <i class="bi bi-unlock me-1.5"></i> Abrir Meu Caixa
            </button>
          </div>
        </div>

        <!-- Caso 2: Caixa Aberto -->
        <div v-else>
          <!-- Info Banner da Sessão Ativa -->
          <div class="via-card mb-4">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4 pb-3 border-bottom">
              <div class="d-flex align-items-center gap-3">
                <div class="station-icon-box rounded-lg d-flex align-items-center justify-content-center">
                  <i class="bi bi-display fs-4" style="color: var(--via-navy);"></i>
                </div>
                <div>
                  <div class="d-flex align-items-center gap-2">
                    <h5 class="fw-bold mb-0 font-headline" style="color: var(--via-navy);">{{ cashStore.currentSession.cash_register?.name }}</h5>
                    <span class="via-badge via-badge--success">Turno Aberto</span>
                  </div>
                  <small class="text-muted d-block mt-0.5">
                    Operador: <strong style="color: var(--via-navy);">{{ authStore.user?.name || 'Você' }}</strong> • Aberto às {{ formatDateTime(cashStore.currentSession.opened_at) }}
                  </small>
                </div>
              </div>

              <!-- Botões de Ação do Operador com Efeito VIA -->
              <div class="d-flex flex-wrap gap-2">
                <button @click="showReceiveOsModal = true" class="via-btn via-btn--primary via-btn--sm">
                  <i class="bi bi-receipt me-1"></i> Receber O.S (Split)
                </button>
                <button @click="showBleedModal = true" class="via-btn via-btn--secondary via-btn--sm">
                  <i class="bi bi-arrow-up-right me-1"></i> Solicitar Sangria
                </button>
                <button @click="showPettyExpenseModal = true" class="via-btn via-btn--outline via-btn--sm">
                  <i class="bi bi-cash-stack me-1"></i> Despesa de Balcão
                </button>
                <button @click="showBlindCloseModal = true" class="via-btn via-btn--outline via-btn--sm">
                  <i class="bi bi-lock me-1"></i> Fechamento Cego
                </button>
              </div>
            </div>

            <!-- Cartões de Métricas Financeiras -->
            <div class="row g-3">
              <div class="col-md-3">
                <div class="via-card via-card--hoverable p-3 h-100">
                  <span class="text-muted small fw-medium d-block">Saldo em Dinheiro (Gaveta)</span>
                  <span class="fs-4 fw-bold font-monospace d-block mt-1" style="color: var(--via-navy);">
                    {{ formatCurrency(cashStore.currentCashBalance) }}
                  </span>
                  <div class="progress mt-2" style="height: 4px;">
                    <div
                      class="progress-bar"
                      role="progressbar"
                      :style="{ width: Math.min(100, cashStore.drawerLimitUsage) + '%', backgroundColor: 'var(--via-navy)' }"
                    ></div>
                  </div>
                  <small class="text-muted d-block mt-1 font-monospace" style="font-size: 0.7rem;">
                    Teto: {{ formatCurrency(cashStore.currentSummary?.max_cash_limit) }} ({{ cashStore.drawerLimitUsage }}%)
                  </small>
                </div>
              </div>

              <div class="col-md-3">
                <div class="via-card via-card--hoverable p-3 h-100">
                  <span class="text-muted small fw-medium d-block">Fundo de Troco Inicial</span>
                  <span class="fs-4 fw-bold font-monospace d-block mt-1" style="color: var(--via-navy);">
                    {{ formatCurrency(cashStore.currentSession.opening_balance) }}
                  </span>
                  <small class="text-muted d-block mt-1" style="font-size: 0.7rem;">Informado na abertura</small>
                </div>
              </div>

              <div class="col-md-3">
                <div class="via-card via-card--hoverable p-3 h-100">
                  <span class="text-muted small fw-medium d-block">Total de Entradas (Turno)</span>
                  <span class="fs-4 fw-bold font-monospace d-block mt-1" style="color: var(--via-navy);">
                    {{ formatCurrency(cashStore.currentSummary?.total_inflows) }}
                  </span>
                  <small class="text-muted d-block mt-1" style="font-size: 0.7rem;">
                    {{ cashStore.currentSummary?.by_payment_method?.length || 0 }} meios de pagamento
                  </small>
                </div>
              </div>

              <div class="col-md-3">
                <div class="via-card via-card--hoverable p-3 h-100">
                  <span class="text-muted small fw-medium d-block">Sangrias em Trânsito</span>
                  <span class="fs-4 fw-bold font-monospace d-block mt-1 text-slate-700">
                    {{ formatCurrency(cashStore.pendingBleedsTotal) }}
                  </span>
                  <small class="text-muted d-block mt-1" style="font-size: 0.7rem;">Aguardando aceite do ADM</small>
                </div>
              </div>
            </div>
          </div>

          <!-- Tabela de Movimentações da Sessão VIA Glass -->
          <div class="via-card p-0 mb-4">
            <div class="p-3 border-bottom d-flex align-items-center justify-content-between">
              <h6 class="fw-bold mb-0 font-headline d-flex align-items-center gap-2" style="color: var(--via-navy);">
                <i class="bi bi-list-nested text-muted"></i> Movimentações do Turno
              </h6>
              <span class="via-badge via-badge--navy">{{ cashStore.recentMovements.length }} registros</span>
            </div>
            <div class="table-responsive">
              <table class="table table-hover align-middle mb-0">
                <thead class="small text-uppercase text-muted" style="background: rgba(10, 31, 59, 0.02);">
                  <tr>
                    <th class="ps-3">Horário</th>
                    <th>Tipo</th>
                    <th>Categoria</th>
                    <th>Descrição</th>
                    <th>Forma</th>
                    <th class="text-end pe-3">Valor</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-if="cashStore.recentMovements.length === 0">
                    <td colspan="6" class="text-center py-4 text-muted small">Nenhum lançamento registrado nesta sessão até o momento.</td>
                  </tr>
                  <tr v-for="m in cashStore.recentMovements" :key="m.id">
                    <td class="ps-3 font-monospace small text-muted">{{ formatDateTime(m.created_at) }}</td>
                    <td>
                      <span :class="['via-badge', m.type === 'inflow' ? 'via-badge--success' : 'via-badge--navy']">
                        {{ m.type === 'inflow' ? '+ Entrada' : '- Saída' }}
                      </span>
                    </td>
                    <td>
                      <span class="badge bg-light text-dark border font-monospace small">
                        {{ m.category }}
                      </span>
                    </td>
                    <td class="small fw-medium" style="color: var(--via-navy);">{{ m.description }}</td>
                    <td>
                      <span class="badge bg-white text-secondary border small">
                        {{ m.payment_method?.name || 'Interno' }}
                      </span>
                    </td>
                    <td class="text-end pe-3 fw-bold font-monospace" style="color: var(--via-navy);">
                      {{ m.type === 'inflow' ? '+' : '-' }} {{ formatCurrency(m.amount) }}
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </section>

      <!-- ================= ABA 2: CAIXA CENTRAL / TESOURARIA ================= -->
      <section v-if="activeTab === 'central'">
        <!-- Status Geral do Cofre Central (Card Dark VIA) -->
        <div class="row g-3 mb-4">
          <div class="col-md-4">
            <div class="via-card via-card--dark p-4 h-100">
              <span class="text-white-50 text-uppercase fw-semibold small tracking-wider">Cofre Geral / Tesouraria</span>
              <h2 class="fw-bold mb-1 font-headline mt-2 text-white">{{ formatCurrency(cashStore.centralSummary?.current_cash_balance || 0) }}</h2>
              <small class="text-white-50">Disponível no Caixa Central da Empresa</small>
            </div>
          </div>
          <div class="col-md-4">
            <div class="via-card via-card--hoverable p-4 h-100">
              <span class="text-muted text-uppercase fw-semibold small tracking-wider">Sangrias em Custódia</span>
              <h2 class="fw-bold mb-1 font-headline mt-2" style="color: var(--via-navy);">{{ cashStore.pendingTransfersToCentral.length }}</h2>
              <small class="text-muted">Malotes físicos aguardando conferência do ADM</small>
            </div>
          </div>
          <div class="col-md-4">
            <div class="via-card via-card--hoverable p-4 h-100 d-flex flex-column justify-content-between">
              <div>
                <span class="text-muted text-uppercase fw-semibold small tracking-wider">Pontos de Caixa Ativos</span>
                <h2 class="fw-bold mb-1 font-headline mt-2" style="color: var(--via-navy);">{{ cashStore.registers.length }}</h2>
              </div>
              <button @click="showNewRegisterModal = true" class="via-btn via-btn--outline via-btn--sm mt-2">
                <i class="bi bi-plus-lg me-1"></i> Novo Ponto de Caixa
              </button>
            </div>
          </div>
        </div>

        <!-- Fila de Sangrias Pendentes (Duplo Aceite do ADM) -->
        <div class="via-card p-0 mb-4">
          <div class="p-3 border-bottom d-flex align-items-center justify-content-between">
            <div class="d-flex align-items-center gap-2">
              <i class="bi bi-box-seam text-slate-700 fs-5"></i>
              <h6 class="fw-bold mb-0 font-headline" style="color: var(--via-navy);">Fila de Sangrias para Conferência (Duplo Aceite)</h6>
            </div>
            <span class="via-badge via-badge--warning">
              {{ cashStore.pendingTransfersToCentral.length }} aguardando
            </span>
          </div>
          <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
              <thead class="small text-uppercase text-muted" style="background: rgba(10, 31, 59, 0.02);">
                <tr>
                  <th class="ps-3">Protocolo</th>
                  <th>Origem (Operador)</th>
                  <th>Horário</th>
                  <th>Observações</th>
                  <th>Valor Físico</th>
                  <th class="text-end pe-3">Ações de Conferência</th>
                </tr>
              </thead>
              <tbody>
                <tr v-if="cashStore.pendingTransfersToCentral.length === 0">
                  <td colspan="6" class="text-center py-4 text-muted small">Nenhuma sangria pendente de conferência no momento.</td>
                </tr>
                <tr v-for="t in cashStore.pendingTransfersToCentral" :key="t.id">
                  <td class="ps-3">
                    <span class="badge bg-dark font-monospace">{{ t.protocol_number }}</span>
                  </td>
                  <td>
                    <strong style="color: var(--via-navy);">{{ t.source_session?.user?.name || 'Operador' }}</strong>
                    <small class="text-muted d-block">{{ t.source_session?.cash_register?.name }}</small>
                  </td>
                  <td class="font-monospace small text-muted">{{ formatDateTime(t.requested_at) }}</td>
                  <td class="small text-muted">{{ t.notes || 'Envelope padrão' }}</td>
                  <td class="fw-bold font-monospace fs-6" style="color: var(--via-navy);">{{ formatCurrency(t.amount) }}</td>
                  <td class="text-end pe-3">
                    <button @click="handleAcceptTransfer(t.id)" class="via-btn via-btn--primary via-btn--sm me-2">
                      <i class="bi bi-check-lg me-1"></i> Confirmar & Aceitar
                    </button>
                    <button @click="openRejectModal(t.id)" class="via-btn via-btn--outline via-btn--sm">
                      <i class="bi bi-x-lg"></i> Recusar
                    </button>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Monitor de Gavetas Operacionais em Tempo Real -->
        <div class="via-card p-4">
          <h6 class="fw-bold mb-3 font-headline d-flex align-items-center gap-2" style="color: var(--via-navy);">
            <i class="bi bi-speedometer2 text-muted"></i> Monitor de Gavetas em Tempo Real
          </h6>
          <div class="row g-3">
            <div v-for="reg in cashStore.registers" :key="reg.id" class="col-md-4">
              <div class="via-card via-card--hoverable p-3 h-100">
                <div class="d-flex align-items-center justify-content-between mb-2">
                  <span class="via-badge via-badge--navy">{{ reg.type_label }}</span>
                  <span :class="['via-badge', reg.active_session ? 'via-badge--success' : 'via-badge--navy']">
                    {{ reg.active_session ? 'Em Turno' : 'Fechado' }}
                  </span>
                </div>
                <h6 class="fw-bold mb-1 font-headline" style="color: var(--via-navy);">{{ reg.name }}</h6>
                <div v-if="reg.active_session" class="mt-2">
                  <small class="text-muted d-block">Operador: <strong style="color: var(--via-navy);">{{ reg.active_session.operator?.name }}</strong></small>
                  <span class="fs-5 fw-bold d-block mt-1 font-monospace" style="color: var(--via-navy);">
                    {{ formatCurrency(reg.active_session.current_cash_balance) }}
                  </span>
                  <small class="text-muted d-block" style="font-size: 0.7rem;">
                    Aberto às {{ formatDateTime(reg.active_session.opened_at) }}
                  </small>
                </div>
                <div v-else class="text-muted small mt-3 py-2">
                  Nenhum operador com caixa aberto.
                </div>
              </div>
            </div>
          </div>
        </div>
      </section>

      <!-- ================= ABA 3: HISTÓRICO DE TRANSFERÊNCIAS ================= -->
      <section v-if="activeTab === 'transfers'">
        <div class="via-card p-0 mb-4">
          <div class="p-3 border-bottom d-flex flex-wrap align-items-center justify-content-between gap-2">
            <h6 class="fw-bold mb-0 font-headline d-flex align-items-center gap-2" style="color: var(--via-navy);">
              <i class="bi bi-journal-text text-muted"></i> Extrato de Sangrias e Transferências
            </h6>
            <div class="d-flex gap-2">
              <select v-model="filterTransferStatus" @change="loadTransfers" class="form-select form-select-sm rounded-pill" style="width: 180px;">
                <option value="">Todos os Status</option>
                <option value="pending">Pendentes</option>
                <option value="accepted">Aceitas</option>
                <option value="rejected">Rejeitadas</option>
              </select>
            </div>
          </div>
          <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
              <thead class="small text-uppercase text-muted" style="background: rgba(10, 31, 59, 0.02);">
                <tr>
                  <th class="ps-3">Protocolo</th>
                  <th>Tipo</th>
                  <th>Origem</th>
                  <th>Destino</th>
                  <th>Valor</th>
                  <th>Data Solicitação</th>
                  <th class="pe-3">Status</th>
                </tr>
              </thead>
              <tbody>
                <tr v-if="transfersList.length === 0">
                  <td colspan="7" class="text-center py-4 text-muted small">Nenhuma transferência encontrada.</td>
                </tr>
                <tr v-for="t in transfersList" :key="t.id">
                  <td class="ps-3">
                    <span class="badge bg-dark font-monospace">{{ t.protocol_number }}</span>
                  </td>
                  <td>
                    <span class="badge bg-light text-dark border">{{ t.transfer_type }}</span>
                  </td>
                  <td class="small" style="color: var(--via-navy);">{{ t.source_session?.cash_register?.name || '-' }}</td>
                  <td class="small" style="color: var(--via-navy);">{{ t.destination_session?.cash_register?.name || '-' }}</td>
                  <td class="fw-bold font-monospace" style="color: var(--via-navy);">{{ formatCurrency(t.amount) }}</td>
                  <td class="font-monospace small text-muted">{{ formatDateTime(t.requested_at) }}</td>
                  <td class="pe-3">
                    <span v-if="t.status === 'accepted'" class="via-badge via-badge--success">Aceito</span>
                    <span v-else-if="t.status === 'pending'" class="via-badge via-badge--warning">Pendente</span>
                    <span v-else-if="t.status === 'rejected'" class="badge bg-danger-subtle text-danger rounded-pill">Rejeitado</span>
                    <span v-else class="badge bg-secondary rounded-pill">{{ t.status }}</span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- ================= MODAIS VIA DESIGN ================= -->

      <!-- 1. Modal Abrir Caixa -->
      <div v-if="showOpenSessionModal" class="modal-backdrop fade show"></div>
      <div v-if="showOpenSessionModal" class="modal fade show d-block" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
          <div class="modal-content via-modal-content">
            <div class="modal-header border-bottom pb-3">
              <h5 class="modal-title fw-bold font-headline" style="color: var(--via-navy);"><i class="bi bi-unlock text-muted me-2"></i>Abertura de Caixa</h5>
              <button type="button" class="btn-close" @click="showOpenSessionModal = false"></button>
            </div>
            <div class="modal-body p-4">
              <div class="mb-3">
                <label class="form-label small fw-semibold text-muted">Ponto de Atendimento / Guichê</label>
                <select v-model="openForm.cash_register_id" class="form-select rounded-lg">
                  <option v-for="r in cashStore.registers.filter(r => r.is_active)" :key="r.id" :value="r.id">
                    {{ r.name }} {{ r.is_central ? '(Cofre Central)' : '' }}
                  </option>
                </select>
              </div>
              <div class="mb-3">
                <label class="form-label small fw-semibold text-muted">Fundo de Troco Inicial (R$)</label>
                <div class="input-group">
                  <span class="input-group-text bg-light text-muted">R$</span>
                  <input v-model.number="openForm.opening_balance" type="number" step="0.01" min="0" class="form-control" placeholder="0,00" />
                </div>
                <small class="text-muted mt-1 d-block">Valor em dinheiro colocado na gaveta para iniciar as operações.</small>
              </div>
            </div>
            <div class="modal-footer border-top pt-3">
              <button type="button" class="via-btn via-btn--secondary" @click="showOpenSessionModal = false">Cancelar</button>
              <button type="button" class="via-btn via-btn--primary" @click="handleOpenSession" :disabled="loading">
                Confirmar Abertura
              </button>
            </div>
          </div>
        </div>
      </div>

      <!-- 2. Modal Solicitar Sangria -->
      <div v-if="showBleedModal" class="modal-backdrop fade show"></div>
      <div v-if="showBleedModal" class="modal fade show d-block" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
          <div class="modal-content via-modal-content">
            <div class="modal-header border-bottom pb-3">
              <h5 class="modal-title fw-bold font-headline" style="color: var(--via-navy);"><i class="bi bi-arrow-up-right text-muted me-2"></i>Solicitar Sangria</h5>
              <button type="button" class="btn-close" @click="showBleedModal = false"></button>
            </div>
            <div class="modal-body p-4">
              <div class="via-card p-3 mb-3">
                <span class="text-muted small d-block">Saldo Disponível em Gaveta</span>
                <span class="fs-5 fw-bold font-monospace" style="color: var(--via-navy);">{{ formatCurrency(cashStore.currentCashBalance) }}</span>
              </div>
              <div class="mb-3">
                <label class="form-label small fw-semibold text-muted">Valor da Sangria (R$)</label>
                <div class="input-group">
                  <span class="input-group-text bg-light text-muted">R$</span>
                  <input v-model.number="bleedForm.amount" type="number" step="0.01" :max="cashStore.currentCashBalance" class="form-control" placeholder="0,00" />
                </div>
              </div>
              <div class="mb-3">
                <label class="form-label small fw-semibold text-muted">Observações / Número do Envelope</label>
                <input v-model="bleedForm.notes" type="text" class="form-control rounded-lg" placeholder="Ex: Malote lacrado 102" />
              </div>
            </div>
            <div class="modal-footer border-top pt-3">
              <button type="button" class="via-btn via-btn--secondary" @click="showBleedModal = false">Cancelar</button>
              <button type="button" class="via-btn via-btn--primary" @click="handleRequestBleed" :disabled="loading">
                Emitir Sangria
              </button>
            </div>
          </div>
        </div>
      </div>

      <!-- 3. Modal Fechamento Cego com Calculadora de Cédulas -->
      <div v-if="showBlindCloseModal" class="modal-backdrop fade show"></div>
      <div v-if="showBlindCloseModal" class="modal fade show d-block" tabindex="-1">
        <div class="modal-dialog modal-lg modal-dialog-centered">
          <div class="modal-content via-modal-content">
            <div class="modal-header border-bottom pb-3">
              <div>
                <h5 class="modal-title fw-bold font-headline" style="color: var(--via-navy);"><i class="bi bi-lock text-muted me-2"></i>Fechamento Cego de Caixa</h5>
                <small class="text-muted">Conte as cédulas e moedas físicas na gaveta. O sistema fará a apuração automática da quebra/sobra.</small>
              </div>
              <button type="button" class="btn-close" @click="showBlindCloseModal = false"></button>
            </div>
            <div class="modal-body p-4">
              <div class="row g-2 mb-3">
                <div v-for="d in denominations" :key="d.denomination" class="col-md-4">
                  <div class="p-2 border rounded-lg bg-light d-flex align-items-center justify-content-between">
                    <div>
                      <span class="fw-semibold small d-block" style="color: var(--via-navy);">{{ d.label }}</span>
                      <small class="text-muted font-monospace">{{ formatCurrency(d.denomination * (d.quantity || 0)) }}</small>
                    </div>
                    <input v-model.number="d.quantity" type="number" min="0" class="form-control form-control-sm text-center font-monospace" style="width: 70px;" placeholder="0" />
                  </div>
                </div>
              </div>

              <div class="p-3 bg-light rounded-lg d-flex align-items-center justify-content-between mb-3 border">
                <span class="fw-semibold text-muted">Total Físico Declarado:</span>
                <span class="fs-4 fw-bold font-monospace" style="color: var(--via-navy);">{{ formatCurrency(calculatedReportedBalance) }}</span>
              </div>

              <div class="mb-3">
                <label class="form-label small fw-semibold text-muted">Observações do Encerramento</label>
                <textarea v-model="blindCloseNotes" class="form-control rounded-lg" rows="2" placeholder="Observações opcionais..."></textarea>
              </div>
            </div>
            <div class="modal-footer border-top pt-3">
              <button type="button" class="via-btn via-btn--secondary" @click="showBlindCloseModal = false">Voltar</button>
              <button type="button" class="via-btn via-btn--primary" @click="handleBlindClose" :disabled="loading">
                Encerrar Turno Definitivamente
              </button>
            </div>
          </div>
        </div>
      </div>

      <!-- 4. Modal Receber O.S com Split -->
      <div v-if="showReceiveOsModal" class="modal-backdrop fade show"></div>
      <div v-if="showReceiveOsModal" class="modal fade show d-block" tabindex="-1">
        <div class="modal-dialog modal-lg modal-dialog-centered">
          <div class="modal-content via-modal-content">
            <div class="modal-header border-bottom pb-3">
              <h5 class="modal-title fw-bold font-headline" style="color: var(--via-navy);"><i class="bi bi-receipt text-muted me-2"></i>Recebimento de O.S (Split Multi-Meios)</h5>
              <button type="button" class="btn-close" @click="showReceiveOsModal = false"></button>
            </div>
            <div class="modal-body p-4">
              <div class="mb-3">
                <label class="form-label small fw-semibold text-muted">Selecione a Ordem de Serviço</label>
                <select v-model="receiveOsForm.order_id" @change="onSelectOrder" class="form-select rounded-lg">
                  <option value="">Selecione uma O.S pendente...</option>
                  <option v-for="ord in ordersList" :key="ord.id" :value="ord.id">
                    O.S #{{ ord.reference_number || ord.id.substring(0,8) }} - {{ ord.customer?.name || 'Cliente' }} (Total: {{ formatCurrency(ord.approved_amount || ord.estimated_cost) }})
                  </option>
                </select>
              </div>

              <div v-if="receiveOsForm.selectedOrder" class="via-card p-3 mb-3">
                <div class="d-flex justify-content-between align-items-center">
                  <span class="small text-muted">Valor Total da O.S:</span>
                  <span class="fw-bold fs-5 font-monospace" style="color: var(--via-navy);">
                    {{ formatCurrency(receiveOsForm.selectedOrder.approved_amount || receiveOsForm.selectedOrder.estimated_cost) }}
                  </span>
                </div>
              </div>

              <!-- Lista de Formas de Pagamento (Split) -->
              <div class="mb-3">
                <div class="d-flex justify-content-between align-items-center mb-2">
                  <span class="small fw-semibold text-muted">Divisão dos Pagamentos</span>
                  <button @click="addSplitRow" type="button" class="via-btn via-btn--outline via-btn--sm py-1 px-2">
                    <i class="bi bi-plus"></i> Adicionar Meio
                  </button>
                </div>

                <div v-for="(split, idx) in receiveOsForm.splits" :key="idx" class="row g-2 align-items-center mb-2">
                  <div class="col-md-5">
                    <select v-model="split.payment_method_id" class="form-select form-select-sm rounded-md">
                      <option v-for="pm in paymentMethodsList" :key="pm.id" :value="pm.id">
                        {{ pm.name }}
                      </option>
                    </select>
                  </div>
                  <div class="col-md-5">
                    <div class="input-group input-group-sm">
                      <span class="input-group-text bg-light text-muted">R$</span>
                      <input v-model.number="split.amount" type="number" step="0.01" class="form-control font-monospace" placeholder="0,00" />
                    </div>
                  </div>
                  <div class="col-md-2 text-end">
                    <button @click="removeSplitRow(idx)" type="button" class="btn btn-outline-secondary btn-sm rounded-circle p-1" :disabled="receiveOsForm.splits.length === 1">
                      <i class="bi bi-trash"></i>
                    </button>
                  </div>
                </div>
              </div>
            </div>
            <div class="modal-footer border-top pt-3">
              <button type="button" class="via-btn via-btn--secondary" @click="showReceiveOsModal = false">Cancelar</button>
              <button type="button" class="via-btn via-btn--primary" @click="handleReceiveOs" :disabled="loading">
                Confirmar Recebimento
              </button>
            </div>
          </div>
        </div>
      </div>

      <!-- 5. Modal Despesa de Balcão -->
      <div v-if="showPettyExpenseModal" class="modal-backdrop fade show"></div>
      <div v-if="showPettyExpenseModal" class="modal fade show d-block" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
          <div class="modal-content via-modal-content">
            <div class="modal-header border-bottom pb-3">
              <h5 class="modal-title fw-bold font-headline" style="color: var(--via-navy);"><i class="bi bi-cash-stack text-muted me-2"></i>Despesa Miúda de Balcão</h5>
              <button type="button" class="btn-close" @click="showPettyExpenseModal = false"></button>
            </div>
            <div class="modal-body p-4">
              <div class="mb-3">
                <label class="form-label small fw-semibold text-muted">Valor da Despesa (R$)</label>
                <div class="input-group">
                  <span class="input-group-text bg-light text-muted">R$</span>
                  <input v-model.number="pettyExpenseForm.amount" type="number" step="0.01" class="form-control font-monospace" placeholder="0,00" />
                </div>
              </div>
              <div class="mb-3">
                <label class="form-label small fw-semibold text-muted">Descrição / Motivo</label>
                <input v-model="pettyExpenseForm.description" type="text" class="form-control rounded-lg" placeholder="Ex: Café / Entrega motoboy" />
              </div>
              <div class="mb-3">
                <label class="form-label small fw-semibold text-muted">Número do Comprovante / Cupom</label>
                <input v-model="pettyExpenseForm.receipt_number" type="text" class="form-control rounded-lg" placeholder="Opcional" />
              </div>
            </div>
            <div class="modal-footer border-top pt-3">
              <button type="button" class="via-btn via-btn--secondary" @click="showPettyExpenseModal = false">Cancelar</button>
              <button type="button" class="via-btn via-btn--primary" @click="handlePettyExpense" :disabled="loading">
                Registrar Saída
              </button>
            </div>
          </div>
        </div>
      </div>

      <!-- 6. Modal Recusar Transferência -->
      <div v-if="showRejectModal" class="modal-backdrop fade show"></div>
      <div v-if="showRejectModal" class="modal fade show d-block" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
          <div class="modal-content via-modal-content">
            <div class="modal-header border-bottom pb-3">
              <h5 class="modal-title fw-bold font-headline" style="color: var(--via-navy);"><i class="bi bi-x-circle text-muted me-2"></i>Contestar Sangria</h5>
              <button type="button" class="btn-close" @click="showRejectModal = false"></button>
            </div>
            <div class="modal-body p-4">
              <label class="form-label small fw-semibold text-muted">Motivo da Recusa / Divergência Física</label>
              <textarea v-model="rejectionReason" class="form-control rounded-lg" rows="3" placeholder="Ex: O envelope continha R$ 700 e não R$ 800 conforme solicitado..."></textarea>
            </div>
            <div class="modal-footer border-top pt-3">
              <button type="button" class="via-btn via-btn--secondary" @click="showRejectModal = false">Cancelar</button>
              <button type="button" class="via-btn via-btn--danger" @click="handleConfirmReject" :disabled="loading">
                Confirmar Recusa
              </button>
            </div>
          </div>
        </div>
      </div>

      <!-- 7. Modal Novo Caixa -->
      <div v-if="showNewRegisterModal" class="modal-backdrop fade show"></div>
      <div v-if="showNewRegisterModal" class="modal fade show d-block" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
          <div class="modal-content via-modal-content">
            <div class="modal-header border-bottom pb-3">
              <h5 class="modal-title fw-bold font-headline" style="color: var(--via-navy);"><i class="bi bi-plus-lg text-muted me-2"></i>Novo Ponto de Caixa</h5>
              <button type="button" class="btn-close" @click="showNewRegisterModal = false"></button>
            </div>
            <div class="modal-body p-4">
              <div class="mb-3">
                <label class="form-label small fw-semibold text-muted">Nome do Caixa</label>
                <input v-model="newRegisterForm.name" type="text" class="form-control rounded-lg" placeholder="Ex: Guichê 2 - Peças" />
              </div>
              <div class="mb-3">
                <label class="form-label small fw-semibold text-muted">Tipo</label>
                <select v-model="newRegisterForm.type" class="form-select rounded-lg">
                  <option value="user_station">Ponto de Atendimento / Guichê</option>
                  <option value="central">Caixa Central / Cofre</option>
                  <option value="mobile">Ponto Móvel / Pátio</option>
                </select>
              </div>
              <div class="mb-3">
                <label class="form-label small fw-semibold text-muted">Teto de Gaveta para Alerta de Sangria (R$)</label>
                <input v-model.number="newRegisterForm.max_cash_limit" type="number" class="form-control rounded-lg" placeholder="2000" />
              </div>
            </div>
            <div class="modal-footer border-top pt-3">
              <button type="button" class="via-btn via-btn--secondary" @click="showNewRegisterModal = false">Cancelar</button>
              <button type="button" class="via-btn via-btn--primary" @click="handleCreateRegister" :disabled="loading">
                Salvar Caixa
              </button>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.app-bg {
  background-color: var(--via-bg);
}

.font-headline {
  font-family: var(--via-font);
}

.tracking-wider {
  letter-spacing: 0.05em;
}

.max-width-md {
  max-width: 440px;
}

.via-alert-success {
  background-color: rgba(5, 150, 105, 0.08);
  border: 1px solid rgba(5, 150, 105, 0.2);
  color: #065f46;
  border-radius: var(--via-radius-md);
}

.via-alert-danger {
  background-color: rgba(225, 29, 72, 0.08);
  border: 1px solid rgba(225, 29, 72, 0.2);
  color: #9f1239;
  border-radius: var(--via-radius-md);
}

.via-warning-box {
  background: linear-gradient(180deg, #FFFBEB 0%, #FEF3C7 100%);
  border: 1px solid rgba(217, 119, 6, 0.25);
  box-shadow: 0 4px 12px -2px rgba(217, 119, 6, 0.1);
}

.via-warning-icon {
  width: 42px;
  height: 42px;
  background-color: rgba(217, 119, 6, 0.18);
  flex-shrink: 0;
}

.empty-icon-box {
  width: 64px;
  height: 64px;
  background-color: rgba(10, 31, 59, 0.04);
}

.station-icon-box {
  width: 48px;
  height: 48px;
  background-color: rgba(10, 31, 59, 0.04);
}
</style>
