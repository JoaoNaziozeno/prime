<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAuthStore } from '../stores/auth';
import orderService, { ORDER_STATUS, formatCurrency } from '../services/orderService';
import cashService from '../services/cashService';
import Sidebar from '../components/Sidebar.vue';

const route = useRoute();
const router = useRouter();
const authStore = useAuthStore();

const order = ref(null);
const loading = ref(true);
const error = ref('');
const success = ref('');
const actionLoading = ref(false);

const statusInfo = computed(() => ORDER_STATUS[order.value?.status] || { label: '—', color: 'secondary', icon: 'bi-circle' });
const isDraft = computed(() => order.value?.status === 'draft');
const canEditQuote = computed(() => isDraft.value);

const serviceLines = computed(() => order.value?.service_lines || []);
const productLines = computed(() => order.value?.product_lines || []);
const servicesSubtotal = computed(() => serviceLines.value.reduce((sum, l) => sum + Number(l.total_price || 0), 0));
const productsSubtotal = computed(() => productLines.value.reduce((sum, l) => sum + Number(l.total_price || 0), 0));
const total = computed(() => servicesSubtotal.value + productsSubtotal.value);
const hasLines = computed(() => serviceLines.value.length + productLines.value.length > 0);

const quoteMeta = computed(() => order.value?.metadata?.quote || {});
const wasRejected = computed(() => isDraft.value && !!quoteMeta.value.rejected_at);

// Linha do tempo do fluxo
const timeline = [
  { key: 'draft', label: 'Orçamento', icon: 'bi-calculator' },
  { key: 'pending_approval', label: 'Aprovação', icon: 'bi-send' },
  { key: 'approved', label: 'Aprovada', icon: 'bi-hand-thumbs-up' },
  { key: 'in_progress', label: 'Execução', icon: 'bi-tools' },
  { key: 'completed', label: 'Concluída', icon: 'bi-flag' },
];
const timelineIndex = computed(() => {
  const status = order.value?.status === 'on_hold' ? 'in_progress' : order.value?.status;
  return timeline.findIndex((t) => t.key === status);
});

const extractError = (err, fallback) => {
  const data = err.response?.data;
  if (data?.errors) return Object.values(data.errors).flat()[0];
  return data?.error || data?.message || fallback;
};

const flash = (message) => {
  success.value = message;
  setTimeout(() => {
    if (success.value === message) success.value = '';
  }, 3500);
};

const fetchOrder = async () => {
  try {
    const response = await orderService.get(route.params.id);
    order.value = response.data;
    error.value = '';
  } catch (err) {
    error.value = extractError(err, 'Erro ao carregar a ordem de serviço.');
  } finally {
    loading.value = false;
  }
};

// Executa uma ação da API, mostra o erro na tela e recarrega a OS
const runAction = async (fn, successMessage) => {
  actionLoading.value = true;
  error.value = '';
  try {
    const result = await fn();
    await fetchOrder();
    if (successMessage) flash(successMessage);
    return result;
  } catch (err) {
    error.value = extractError(err, 'Não foi possível concluir a operação.');
    return null;
  } finally {
    actionLoading.value = false;
  }
};

// ---------------------------------------------------------------------------
// Etapa 3: Orçamento (serviços e peças)
// ---------------------------------------------------------------------------
const catalogType = ref(null); // 'service' | 'product'
const catalogSearch = ref('');
const catalogResults = ref([]);
const catalogLoading = ref(false);
const pendingItem = ref(null);
const pendingQty = ref(1);
const pendingPrice = ref(0);
const pendingEmployeeId = ref('');
const assignableEmployees = ref([]);

const fetchEmployees = async () => {
  try {
    const res = await orderService.listAssignableEmployees();
    assignableEmployees.value = res.data?.data || [];
  } catch {
    assignableEmployees.value = [];
  }
};

const openCatalog = (type) => {
  catalogType.value = type;
  catalogSearch.value = '';
  catalogResults.value = [];
  pendingItem.value = null;
  pendingEmployeeId.value = '';
  searchCatalog();
};

const closeCatalog = () => {
  catalogType.value = null;
  pendingItem.value = null;
};

const searchCatalog = async () => {
  catalogLoading.value = true;
  try {
    const term = catalogSearch.value.trim();
    const response = catalogType.value === 'service'
      ? await orderService.searchServices(term)
      : await orderService.searchProducts(term);
    catalogResults.value = (response.data.data || []).filter((i) => i.is_active !== false);
  } catch (err) {
    console.error('Erro ao buscar catálogo:', err);
  } finally {
    catalogLoading.value = false;
  }
};

let catalogTimer = null;
watch(catalogSearch, () => {
  clearTimeout(catalogTimer);
  catalogTimer = setTimeout(searchCatalog, 300);
});

const pickItem = (item) => {
  pendingItem.value = item;
  pendingQty.value = 1;
  pendingPrice.value = Number(catalogType.value === 'service' ? item.base_price : item.unit_price) || 0;
  pendingEmployeeId.value = '';
};

const stockWarning = computed(() => {
  if (catalogType.value !== 'product' || !pendingItem.value) return '';
  const stock = Number(pendingItem.value.stock_quantity || 0);
  if (stock <= 0) return 'Produto sem estoque: a OS não poderá ser iniciada até haver reposição.';
  if (Number(pendingQty.value) > stock) return `Quantidade maior que o estoque disponível (${stock}).`;
  return '';
});

const addPendingItem = async () => {
  if (!pendingItem.value || Number(pendingQty.value) <= 0) return;
  const payload = { quantity: Number(pendingQty.value), unit_price: Number(pendingPrice.value) };
  if (catalogType.value === 'service' && pendingEmployeeId.value) {
    payload.employee_id = Number(pendingEmployeeId.value);
  }
  const id = order.value.id;

  const ok = await runAction(
    () => (catalogType.value === 'service'
      ? orderService.addServiceLine(id, { service_id: pendingItem.value.id, ...payload })
      : orderService.addProductLine(id, { product_id: pendingItem.value.id, ...payload })),
    'Item adicionado ao orçamento.'
  );
  if (ok) {
    pendingItem.value = null;
    pendingEmployeeId.value = '';
    catalogSearch.value = '';
  }
};

const assignServiceEmployee = (line, rawEmployeeId) => {
  const employeeId = rawEmployeeId ? Number(rawEmployeeId) : null;
  if ((line.employee_id || null) === employeeId) return;
  const id = order.value.id;
  runAction(() => orderService.updateServiceLine(id, line.id, { employee_id: employeeId }));
};

const updateLine = (type, line, field, value) => {
  const numeric = Number(value);
  if (Number.isNaN(numeric) || numeric < 0 || Number(line[field]) === numeric) return;
  if (field === 'quantity' && numeric <= 0) return;

  const id = order.value.id;
  runAction(() => (type === 'service'
    ? orderService.updateServiceLine(id, line.id, { [field]: numeric })
    : orderService.updateProductLine(id, line.id, { [field]: numeric })));
};

const removeLine = (type, line) => {
  const id = order.value.id;
  runAction(
    () => (type === 'service' ? orderService.removeServiceLine(id, line.id) : orderService.removeProductLine(id, line.id)),
    'Item removido do orçamento.'
  );
};

// ---------------------------------------------------------------------------
// Etapa 4: Envio do orçamento (link do portal + WhatsApp)
// ---------------------------------------------------------------------------
const quoteLink = ref('');
const copied = ref(false);

const sendQuote = async () => {
  const response = await runAction(() => orderService.sendQuote(order.value.id), 'Link de aprovação gerado.');
  if (response) {
    const tenant = authStore.tenantSlug;
    quoteLink.value = `${window.location.origin}/orcamento/${encodeURIComponent(tenant)}/${response.data.token}`;
  }
};

const copyLink = async () => {
  try {
    await navigator.clipboard.writeText(quoteLink.value);
    copied.value = true;
    setTimeout(() => (copied.value = false), 2000);
  } catch {
    window.prompt('Copie o link:', quoteLink.value);
  }
};

// wa.me exige o número com DDI, só dígitos (ex.: 5511988887777)
const whatsappPhone = computed(() => {
  const digits = String(order.value?.customer?.phone || '').replace(/\D/g, '');
  if (!digits) return '';
  if ((digits.length === 12 || digits.length === 13) && digits.startsWith('55')) return digits;
  if (digits.length === 10 || digits.length === 11) return `55${digits}`;
  return digits;
});

const whatsappUrl = computed(() => {
  if (!quoteLink.value || !order.value) return '';
  const firstName = (order.value.customer?.name || '').split(' ')[0];
  const plate = order.value.vehicle?.plate ? ` do veículo ${order.value.vehicle.plate}` : '';
  const message = [
    `Olá${firstName ? `, ${firstName}` : ''}! Aqui é da ${authStore.tenantName || 'oficina'}.`,
    `O orçamento da OS ${order.value.reference_number}${plate} ficou em ${formatCurrency(total.value)}.`,
    `Confira os itens e aprove ou recuse por este link: ${quoteLink.value}`,
  ].join('\n\n');
  const base = whatsappPhone.value ? `https://wa.me/${whatsappPhone.value}` : 'https://wa.me/';
  return `${base}?text=${encodeURIComponent(message)}`;
});

// ---------------------------------------------------------------------------
// Ações de status (aprovar no balcão, iniciar, pausar, concluir, cancelar)
// ---------------------------------------------------------------------------
const reasonModal = ref(null); // { title, label, required, confirmLabel, action }
const reasonText = ref('');

const askReason = (config) => {
  reasonText.value = '';
  reasonModal.value = config;
};

const confirmReason = async () => {
  const config = reasonModal.value;
  if (config.required && !reasonText.value.trim()) return;
  reasonModal.value = null;
  await config.action(reasonText.value.trim() || null);
};

const approveAtCounter = () => {
  if (!window.confirm(`Aprovar o orçamento de ${formatCurrency(total.value)} em nome do cliente?`)) return;
  runAction(() => orderService.approve(order.value.id, total.value), 'Orçamento aprovado.');
};

const startOrder = () => runAction(() => orderService.start(order.value.id), 'Execução iniciada e peças baixadas do estoque.');

const holdOrder = () => askReason({
  title: 'Pausar execução',
  label: 'Motivo da pausa',
  required: true,
  confirmLabel: 'Pausar',
  action: (reason) => runAction(() => orderService.hold(order.value.id, reason), 'OS pausada.'),
});

const resumeOrder = () => runAction(() => orderService.resume(order.value.id), 'Execução retomada.');

const cancelOrder = () => askReason({
  title: 'Cancelar OS',
  label: 'Motivo do cancelamento (opcional)',
  required: false,
  confirmLabel: 'Cancelar OS',
  action: (reason) => runAction(() => orderService.cancel(order.value.id, reason), 'OS cancelada.'),
});

const pendingServiceLines = computed(() => serviceLines.value.filter((l) => !['completed', 'cancelled'].includes(l.status)));

const completeOrder = () => {
  if (pendingServiceLines.value.length > 0
    && !window.confirm(`Há ${pendingServiceLines.value.length} serviço(s) não concluído(s). Concluir a OS mesmo assim?`)) {
    return;
  }
  runAction(() => orderService.complete(order.value.id, total.value), 'OS concluída. Lance o pagamento no caixa.');
};

const toggleServiceLine = (line) => {
  const id = order.value.id;
  if (line.status === 'pending') {
    runAction(() => orderService.startServiceLine(id, line.id));
  } else if (line.status === 'in_progress') {
    runAction(() => orderService.completeServiceLine(id, line.id));
  }
};

const lineStatus = {
  pending: { label: 'Pendente', color: 'secondary' },
  in_progress: { label: 'Em andamento', color: 'primary' },
  completed: { label: 'Concluído', color: 'success' },
  cancelled: { label: 'Cancelado', color: 'danger' },
};

// ---------------------------------------------------------------------------
// Etapa 6: Pagamento no caixa
// ---------------------------------------------------------------------------
const invoice = computed(() => order.value?.invoice || null);
const amountDue = computed(() => {
  const billed = Number(order.value?.approved_amount) > 0 ? Number(order.value.approved_amount) : total.value;
  return Math.max(0, Math.round((billed - Number(invoice.value?.paid_amount || 0)) * 100) / 100);
});
const isPaid = computed(() => invoice.value?.status === 'paid' || (invoice.value && amountDue.value === 0));

const showPayment = ref(false);
const paymentLoading = ref(false);
const paymentError = ref('');
const cashSession = ref(null);
const paymentMethods = ref([]);
const splits = ref([]);

const splitsTotal = computed(() => splits.value.reduce((sum, s) => sum + Number(s.amount || 0), 0));
const splitsRemaining = computed(() => Math.round((amountDue.value - splitsTotal.value) * 100) / 100);

const openPayment = async () => {
  showPayment.value = true;
  paymentError.value = '';
  paymentLoading.value = true;
  try {
    const [sessionRes, methodsRes] = await Promise.all([cashService.getCurrentSession(), cashService.getPaymentMethods()]);
    cashSession.value = sessionRes.data.has_active_session ? sessionRes.data.session : null;
    paymentMethods.value = (methodsRes.data || []).filter((m) => m.is_active !== false);
    splits.value = [{ payment_method_id: paymentMethods.value[0]?.id || '', amount: amountDue.value }];
  } catch (err) {
    paymentError.value = extractError(err, 'Erro ao carregar o caixa.');
  } finally {
    paymentLoading.value = false;
  }
};

const addSplit = () => {
  splits.value.push({ payment_method_id: paymentMethods.value[0]?.id || '', amount: Math.max(0, splitsRemaining.value) });
};

const removeSplit = (index) => splits.value.splice(index, 1);

const submitPayment = async () => {
  paymentError.value = '';
  const validSplits = splits.value
    .filter((s) => s.payment_method_id && Number(s.amount) > 0)
    .map((s) => ({ payment_method_id: s.payment_method_id, amount: Number(s.amount) }));

  if (validSplits.length === 0) {
    paymentError.value = 'Informe ao menos uma forma de pagamento com valor.';
    return;
  }
  if (splitsRemaining.value < 0) {
    paymentError.value = 'A soma dos pagamentos passa do valor em aberto.';
    return;
  }

  paymentLoading.value = true;
  try {
    await cashService.receiveOrderPayment(cashSession.value.id, order.value.id, validSplits);
    showPayment.value = false;
    await fetchOrder();
    flash('Pagamento lançado no caixa.');
  } catch (err) {
    paymentError.value = extractError(err, 'Erro ao lançar o pagamento.');
  } finally {
    paymentLoading.value = false;
  }
};

const handleKeyDown = (e) => {
  if (e.key !== 'Escape') return;
  if (showPayment.value) showPayment.value = false;
  else if (reasonModal.value) reasonModal.value = null;
  else if (catalogType.value) closeCatalog();
};

onMounted(() => {
  window.addEventListener('keydown', handleKeyDown);
  fetchOrder();
  fetchEmployees();
});

onUnmounted(() => {
  window.removeEventListener('keydown', handleKeyDown);
  clearTimeout(catalogTimer);
});
</script>

<template>
  <div class="d-flex">
    <Sidebar />

    <div class="flex-grow-1 min-vh-100 p-4" style="margin-left: 260px;">
      <!-- Cabeçalho -->
      <header class="d-flex justify-content-between align-items-center pb-4 mb-4 border-bottom">
        <div>
          <button class="btn btn-link text-muted small p-0 text-decoration-none mb-1" @click="router.push({ name: 'orders' })">
            <i class="bi bi-arrow-left"></i> Ordens de Serviço
          </button>
          <h1 class="h3 fw-bold text-slate-900 mb-0 font-headline d-flex align-items-center gap-3">
            <span class="font-monospace">{{ order?.reference_number || '...' }}</span>
            <span v-if="order" class="badge rounded-pill px-3 py-2 fs-6" :class="`bg-${statusInfo.color}-soft text-${statusInfo.color}`">
              <i class="bi me-1" :class="statusInfo.icon"></i>{{ statusInfo.label }}
            </span>
          </h1>
        </div>
        <span class="badge bg-slate-900 text-white px-3 py-2 fw-semibold">
          Oficina: {{ authStore.tenantName || 'Carregando...' }}
        </span>
      </header>

      <div v-if="loading" class="text-center py-5">
        <div class="spinner-border text-primary" role="status"></div>
      </div>

      <template v-else-if="order">
        <div v-if="error" class="alert alert-danger rounded-lg shadow-sm d-flex justify-content-between align-items-center">
          <span><i class="bi bi-exclamation-triangle me-2"></i>{{ error }}</span>
          <button type="button" class="btn-close" @click="error = ''"></button>
        </div>
        <div v-if="success" class="alert alert-success rounded-lg shadow-sm">
          <i class="bi bi-check-circle me-2"></i>{{ success }}
        </div>

        <!-- Linha do tempo -->
        <div v-if="order.status !== 'cancelled'" class="card border-0 shadow-xs rounded-xl mb-4">
          <div class="card-body d-flex justify-content-between px-5 py-3">
            <div
              v-for="(step, index) in timeline"
              :key="step.key"
              class="d-flex flex-column align-items-center timeline-step"
              :class="{ done: index < timelineIndex, current: index === timelineIndex }"
            >
              <div class="timeline-circle"><i class="bi" :class="index < timelineIndex ? 'bi-check-lg' : step.icon"></i></div>
              <small class="fw-semibold mt-1">{{ step.label }}</small>
            </div>
          </div>
        </div>
        <div v-else class="alert alert-danger rounded-xl">
          <i class="bi bi-x-circle me-2"></i>OS cancelada.
          <span v-if="order.metadata?.cancellation_reason">Motivo: {{ order.metadata.cancellation_reason }}</span>
        </div>

        <!-- Aviso de recusa do cliente -->
        <div v-if="wasRejected" class="alert alert-warning rounded-xl d-flex gap-3 align-items-start">
          <i class="bi bi-hand-thumbs-down fs-4"></i>
          <div>
            <strong>O cliente recusou o orçamento</strong> em {{ new Date(quoteMeta.rejected_at).toLocaleString('pt-BR') }}.
            <div v-if="quoteMeta.rejection_reason" class="small mt-1">Motivo: “{{ quoteMeta.rejection_reason }}”</div>
            <div class="small text-muted mt-1">Ajuste os itens e envie um novo link.</div>
          </div>
        </div>

        <div class="row g-4">
          <!-- Coluna principal -->
          <div class="col-lg-8">
            <!-- Veículo / cliente / relato -->
            <div class="card border-0 shadow-xs rounded-xl mb-4">
              <div class="card-body row g-3">
                <div class="col-md-4">
                  <span class="text-muted small fw-semibold d-block">Veículo</span>
                  <span class="badge bg-light text-slate-900 border font-monospace fs-6 my-1">{{ order.vehicle?.plate || '—' }}</span>
                  <div class="small text-slate-700">{{ order.vehicle?.brand }} {{ order.vehicle?.model }} {{ order.vehicle?.year }}</div>
                </div>
                <div class="col-md-4">
                  <span class="text-muted small fw-semibold d-block">Cliente</span>
                  <div class="fw-semibold text-slate-900">{{ order.customer?.name }}</div>
                  <div class="small text-muted">{{ order.customer?.phone || 'Sem telefone' }}</div>
                </div>
                <div class="col-md-4">
                  <span class="text-muted small fw-semibold d-block">Aberta em</span>
                  <div class="small text-slate-700">{{ new Date(order.created_at).toLocaleString('pt-BR') }}</div>
                </div>
                <div class="col-12">
                  <span class="text-muted small fw-semibold d-block">Relato do problema</span>
                  <p class="mb-0 text-slate-900" style="white-space: pre-line;">{{ order.description || '—' }}</p>
                </div>
              </div>
            </div>

            <!-- Orçamento: Serviços -->
            <div class="card border-0 shadow-xs rounded-xl mb-4">
              <div class="card-header bg-white border-0 pt-3 px-4 d-flex justify-content-between align-items-center">
                <h6 class="fw-bold text-slate-900 mb-0"><i class="bi bi-wrench-adjustable me-2"></i>Serviços / Mão de obra</h6>
                <button v-if="canEditQuote" class="btn btn-sm btn-outline-primary rounded-lg fw-semibold" @click="openCatalog('service')">
                  <i class="bi bi-plus-lg"></i> Adicionar serviço
                </button>
              </div>
              <div class="card-body px-0 pb-2">
                <table v-if="serviceLines.length" class="table align-middle mb-0">
                  <thead class="table-light">
                    <tr>
                      <th class="ps-4">Serviço</th>
                      <th style="width: 190px;">Responsável</th>
                      <th style="width: 110px;">Qtd</th>
                      <th style="width: 140px;">Valor unit.</th>
                      <th style="width: 130px;" class="text-end">Subtotal</th>
                      <th style="width: 150px;" class="text-end pe-4"></th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="line in serviceLines" :key="line.id">
                      <td class="ps-4">
                        <div class="fw-semibold text-slate-900">{{ line.service?.name }}</div>
                        <span v-if="!isDraft" class="badge" :class="`bg-${lineStatus[line.status]?.color}-soft text-${lineStatus[line.status]?.color}`">
                          {{ lineStatus[line.status]?.label }}
                        </span>
                      </td>
                      <td>
                        <select
                          v-if="canEditQuote || order.status === 'in_progress'"
                          class="form-select form-select-sm"
                          :value="line.employee_id || ''"
                          @change="assignServiceEmployee(line, $event.target.value)"
                        >
                          <option value="">Sem responsável</option>
                          <option v-for="emp in assignableEmployees" :key="emp.id" :value="emp.id">
                            {{ emp.display_name || emp.nickname || emp.name }} ({{ emp.function_label }})
                          </option>
                        </select>
                        <span v-else class="text-slate-700 small fw-semibold">
                          {{ line.employee?.display_name || line.employee?.nickname || line.employee?.name || '—' }}
                        </span>
                      </td>
                      <td>
                        <input v-if="canEditQuote" type="number" min="0.01" step="0.5" class="form-control form-control-sm" :value="Number(line.quantity)" @change="updateLine('service', line, 'quantity', $event.target.value)" />
                        <span v-else>{{ Number(line.quantity) }}</span>
                      </td>
                      <td>
                        <input v-if="canEditQuote" type="number" min="0" step="0.01" class="form-control form-control-sm" :value="Number(line.unit_price)" @change="updateLine('service', line, 'unit_price', $event.target.value)" />
                        <span v-else>{{ formatCurrency(line.unit_price) }}</span>
                      </td>
                      <td class="text-end fw-semibold">{{ formatCurrency(line.total_price) }}</td>
                      <td class="text-end pe-4">
                        <button v-if="canEditQuote" class="btn btn-sm btn-outline-danger rounded-lg" title="Remover" @click="removeLine('service', line)">
                          <i class="bi bi-trash"></i>
                        </button>
                        <button
                          v-else-if="order.status === 'in_progress' && ['pending', 'in_progress'].includes(line.status)"
                          class="btn btn-sm rounded-lg fw-semibold"
                          :class="line.status === 'pending' ? 'btn-outline-primary' : 'btn-success'"
                          :disabled="actionLoading"
                          @click="toggleServiceLine(line)"
                        >
                          {{ line.status === 'pending' ? 'Iniciar' : 'Concluir' }}
                        </button>
                      </td>
                    </tr>
                  </tbody>
                </table>
                <p v-else class="text-muted small px-4 mb-2">Nenhum serviço no orçamento.</p>
              </div>
            </div>

            <!-- Orçamento: Peças -->
            <div class="card border-0 shadow-xs rounded-xl mb-4">
              <div class="card-header bg-white border-0 pt-3 px-4 d-flex justify-content-between align-items-center">
                <h6 class="fw-bold text-slate-900 mb-0"><i class="bi bi-box-seam me-2"></i>Peças</h6>
                <button v-if="canEditQuote" class="btn btn-sm btn-outline-primary rounded-lg fw-semibold" @click="openCatalog('product')">
                  <i class="bi bi-plus-lg"></i> Adicionar peça
                </button>
              </div>
              <div class="card-body px-0 pb-2">
                <table v-if="productLines.length" class="table align-middle mb-0">
                  <thead class="table-light">
                    <tr>
                      <th class="ps-4">Peça</th>
                      <th style="width: 110px;">Qtd</th>
                      <th style="width: 140px;">Valor unit.</th>
                      <th style="width: 130px;" class="text-end">Subtotal</th>
                      <th style="width: 150px;" class="text-end pe-4"></th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="line in productLines" :key="line.id">
                      <td class="ps-4">
                        <div class="fw-semibold text-slate-900">{{ line.product?.name }}</div>
                        <small class="text-muted">
                          <span v-if="line.product?.sku">{{ line.product.sku }} • </span>
                          <span :class="Number(line.product?.stock_quantity) < Number(line.quantity) && ['draft', 'pending_approval', 'approved'].includes(order.status) ? 'text-danger fw-semibold' : ''">
                            Estoque: {{ line.product?.stock_quantity ?? 0 }}
                          </span>
                        </small>
                      </td>
                      <td>
                        <input v-if="canEditQuote" type="number" min="1" step="1" class="form-control form-control-sm" :value="Number(line.quantity)" @change="updateLine('product', line, 'quantity', $event.target.value)" />
                        <span v-else>{{ Number(line.quantity) }}</span>
                      </td>
                      <td>
                        <input v-if="canEditQuote" type="number" min="0" step="0.01" class="form-control form-control-sm" :value="Number(line.unit_price)" @change="updateLine('product', line, 'unit_price', $event.target.value)" />
                        <span v-else>{{ formatCurrency(line.unit_price) }}</span>
                      </td>
                      <td class="text-end fw-semibold">{{ formatCurrency(line.total_price) }}</td>
                      <td class="text-end pe-4">
                        <button v-if="canEditQuote" class="btn btn-sm btn-outline-danger rounded-lg" title="Remover" @click="removeLine('product', line)">
                          <i class="bi bi-trash"></i>
                        </button>
                      </td>
                    </tr>
                  </tbody>
                </table>
                <p v-else class="text-muted small px-4 mb-2">Nenhuma peça no orçamento.</p>
              </div>
            </div>
          </div>

          <!-- Coluna lateral: total e ações -->
          <div class="col-lg-4">
            <div class="card border-0 shadow-xs rounded-xl mb-4 sticky-top" style="top: 1rem;">
              <div class="card-body p-4">
                <div class="d-flex justify-content-between small text-muted mb-1">
                  <span>Serviços</span><span>{{ formatCurrency(servicesSubtotal) }}</span>
                </div>
                <div class="d-flex justify-content-between small text-muted mb-2">
                  <span>Peças</span><span>{{ formatCurrency(productsSubtotal) }}</span>
                </div>
                <div class="d-flex justify-content-between align-items-baseline border-top pt-2 mb-4">
                  <span class="fw-bold text-slate-900">Total</span>
                  <span class="fs-3 fw-bold text-slate-900">{{ formatCurrency(total) }}</span>
                </div>

                <!-- Rascunho -->
                <template v-if="order.status === 'draft'">
                  <button class="btn btn-primary w-100 fw-semibold rounded-lg mb-2" :disabled="!hasLines || actionLoading" @click="sendQuote">
                    <i class="bi bi-send me-1"></i> Enviar orçamento ao cliente
                  </button>
                  <small v-if="!hasLines" class="d-block text-muted text-center mb-2">Adicione serviços ou peças para enviar.</small>
                  <button class="btn btn-outline-secondary w-100 fw-semibold rounded-lg mb-2" :disabled="!hasLines || actionLoading" @click="approveAtCounter">
                    <i class="bi bi-shop me-1"></i> Aprovar no balcão
                  </button>
                </template>

                <!-- Aguardando aprovação: link + WhatsApp -->
                <template v-if="order.status === 'pending_approval'">
                  <div class="bg-warning-soft rounded-lg p-3 mb-3 small">
                    <i class="bi bi-hourglass-split me-1"></i>
                    Aguardando resposta do cliente.
                    <span v-if="quoteMeta.expires_at">Link válido até {{ new Date(quoteMeta.expires_at).toLocaleDateString('pt-BR') }}.</span>
                  </div>

                  <template v-if="quoteLink">
                    <div class="input-group input-group-sm mb-2">
                      <input :value="quoteLink" readonly class="form-control font-monospace" @focus="$event.target.select()" />
                      <button class="btn btn-outline-secondary" @click="copyLink">
                        <i class="bi" :class="copied ? 'bi-check-lg' : 'bi-clipboard'"></i>
                      </button>
                    </div>
                    <a :href="whatsappUrl" target="_blank" rel="noopener" class="btn btn-whatsapp w-100 fw-semibold rounded-lg mb-2">
                      <i class="bi bi-whatsapp me-1"></i> Enviar pelo WhatsApp
                    </a>
                    <small v-if="!whatsappPhone" class="d-block text-muted mb-2">Cliente sem telefone: você escolhe o contato no WhatsApp.</small>
                  </template>
                  <button class="btn btn-outline-primary w-100 fw-semibold rounded-lg mb-2" :disabled="actionLoading" @click="sendQuote">
                    <i class="bi bi-link-45deg me-1"></i> {{ quoteLink ? 'Gerar novo link' : 'Gerar link de aprovação' }}
                  </button>
                  <small v-if="quoteLink" class="d-block text-muted mb-2">Gerar um novo link invalida o anterior.</small>
                  <button class="btn btn-outline-secondary w-100 fw-semibold rounded-lg mb-2" :disabled="actionLoading" @click="approveAtCounter">
                    <i class="bi bi-shop me-1"></i> Aprovar no balcão
                  </button>
                </template>

                <!-- Aprovada -->
                <template v-if="order.status === 'approved'">
                  <div class="bg-info-soft rounded-lg p-3 mb-3 small">
                    <i class="bi bi-hand-thumbs-up me-1"></i>
                    Aprovada<span v-if="quoteMeta.approved_at"> pelo cliente em {{ new Date(quoteMeta.approved_at).toLocaleString('pt-BR') }}</span>.
                  </div>
                  <button class="btn btn-primary w-100 fw-semibold rounded-lg mb-2" :disabled="actionLoading" @click="startOrder">
                    <i class="bi bi-play-fill me-1"></i> Iniciar execução
                  </button>
                  <small class="d-block text-muted text-center mb-2">As peças são baixadas do estoque ao iniciar.</small>
                </template>

                <!-- Em execução / pausada -->
                <template v-if="order.status === 'in_progress'">
                  <button class="btn btn-success w-100 fw-semibold rounded-lg mb-2" :disabled="actionLoading" @click="completeOrder">
                    <i class="bi bi-flag me-1"></i> Concluir OS
                  </button>
                  <button class="btn btn-outline-secondary w-100 fw-semibold rounded-lg mb-2" :disabled="actionLoading" @click="holdOrder">
                    <i class="bi bi-pause-circle me-1"></i> Pausar
                  </button>
                </template>
                <template v-if="order.status === 'on_hold'">
                  <div class="bg-dark-soft rounded-lg p-3 mb-3 small">
                    <i class="bi bi-pause-circle me-1"></i> Pausada<span v-if="order.metadata?.hold_reason">: {{ order.metadata.hold_reason }}</span>
                  </div>
                  <button class="btn btn-primary w-100 fw-semibold rounded-lg mb-2" :disabled="actionLoading" @click="resumeOrder">
                    <i class="bi bi-play-fill me-1"></i> Retomar execução
                  </button>
                </template>

                <!-- Concluída: pagamento -->
                <template v-if="order.status === 'completed'">
                  <div v-if="isPaid" class="bg-success-soft rounded-lg p-3 mb-2 small text-success fw-semibold">
                    <i class="bi bi-check-circle me-1"></i> Pagamento quitado ({{ formatCurrency(invoice.paid_amount) }}).
                  </div>
                  <template v-else>
                    <div class="d-flex justify-content-between small mb-1" v-if="invoice">
                      <span class="text-muted">Já pago</span><span>{{ formatCurrency(invoice.paid_amount) }}</span>
                    </div>
                    <div class="d-flex justify-content-between fw-semibold mb-3">
                      <span>Em aberto</span><span class="text-danger">{{ formatCurrency(amountDue) }}</span>
                    </div>
                    <button class="btn btn-success w-100 fw-semibold rounded-lg mb-2" @click="openPayment">
                      <i class="bi bi-cash-coin me-1"></i> Receber pagamento
                    </button>
                  </template>
                </template>

                <button
                  v-if="['draft', 'pending_approval', 'approved', 'on_hold'].includes(order.status)"
                  class="btn btn-link text-danger w-100 small text-decoration-none mt-2"
                  :disabled="actionLoading"
                  @click="cancelOrder"
                >
                  Cancelar OS
                </button>
              </div>
            </div>
          </div>
        </div>
      </template>

      <div v-else class="alert alert-danger rounded-lg">{{ error || 'Ordem de serviço não encontrada.' }}</div>

      <!-- Modal: catálogo de serviços / peças -->
      <div v-if="catalogType" class="modal-overlay" @click.self="closeCatalog">
        <div class="modal-dialog modal-dialog-centered" style="max-width: 620px;">
          <div class="modal-content bg-white shadow-lg border-0 rounded-xl overflow-hidden">
            <div class="modal-header px-4 py-3 border-bottom">
              <h5 class="fw-bold text-slate-900 mb-0">{{ catalogType === 'service' ? 'Adicionar serviço' : 'Adicionar peça' }}</h5>
              <button type="button" class="btn-close" @click="closeCatalog"></button>
            </div>
            <div class="modal-body px-4 py-3">
              <template v-if="!pendingItem">
                <input v-model="catalogSearch" type="text" class="form-control rounded-lg mb-3" :placeholder="catalogType === 'service' ? 'Buscar serviço...' : 'Buscar peça por nome ou SKU...'" autofocus />
                <div v-if="catalogLoading" class="text-center py-3"><div class="spinner-border spinner-border-sm"></div></div>
                <div v-else-if="catalogResults.length" class="list-group catalog-list">
                  <button v-for="item in catalogResults" :key="item.id" type="button" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center" @click="pickItem(item)">
                    <div>
                      <div class="fw-semibold">{{ item.name }}</div>
                      <small v-if="catalogType === 'product'" class="text-muted">
                        {{ item.sku }} •
                        <span :class="Number(item.stock_quantity) <= 0 ? 'text-danger fw-semibold' : ''">Estoque: {{ item.stock_quantity ?? 0 }}</span>
                      </small>
                      <small v-else-if="item.estimated_hours" class="text-muted">{{ item.estimated_hours }}h estimadas</small>
                    </div>
                    <span class="fw-semibold">{{ formatCurrency(catalogType === 'service' ? item.base_price : item.unit_price) }}</span>
                  </button>
                </div>
                <p v-else class="text-muted small text-center py-3 mb-0">Nada encontrado no catálogo.</p>
              </template>

              <template v-else>
                <div class="fw-bold text-slate-900 mb-3">{{ pendingItem.name }}</div>
                <div class="row g-3">
                  <div class="col-6">
                    <label class="form-label small fw-semibold">Quantidade {{ catalogType === 'service' ? '(horas/unid.)' : '' }}</label>
                    <input v-model="pendingQty" type="number" :min="catalogType === 'product' ? 1 : 0.01" :step="catalogType === 'product' ? 1 : 0.5" class="form-control rounded-lg" />
                  </div>
                  <div class="col-6">
                    <label class="form-label small fw-semibold">Valor unitário</label>
                    <input v-model="pendingPrice" type="number" min="0" step="0.01" class="form-control rounded-lg" />
                  </div>
                  <div v-if="catalogType === 'service'" class="col-12">
                    <label class="form-label small fw-semibold">Profissional responsável (opcional)</label>
                    <select v-model="pendingEmployeeId" class="form-select rounded-lg">
                      <option value="">Sem responsável definido</option>
                      <option v-for="emp in assignableEmployees" :key="emp.id" :value="emp.id">
                        {{ emp.display_name || emp.nickname || emp.name }} ({{ emp.function_label }})
                      </option>
                    </select>
                  </div>
                </div>
                <div v-if="stockWarning" class="alert alert-warning small py-2 mt-3 mb-0"><i class="bi bi-exclamation-triangle me-1"></i>{{ stockWarning }}</div>
                <div class="d-flex justify-content-between align-items-center mt-3">
                  <span class="text-muted small">Subtotal: <strong>{{ formatCurrency(pendingQty * pendingPrice) }}</strong></span>
                  <div class="d-flex gap-2">
                    <button class="btn btn-outline-secondary rounded-lg" @click="pendingItem = null">Voltar</button>
                    <button class="btn btn-primary rounded-lg fw-semibold" :disabled="actionLoading" @click="addPendingItem">Adicionar</button>
                  </div>
                </div>
              </template>
            </div>
          </div>
        </div>
      </div>

      <!-- Modal: motivo (pausar / cancelar) -->
      <div v-if="reasonModal" class="modal-overlay" @click.self="reasonModal = null">
        <div class="modal-dialog modal-dialog-centered" style="max-width: 480px;">
          <div class="modal-content bg-white shadow-lg border-0 rounded-xl overflow-hidden">
            <div class="modal-header px-4 py-3 border-bottom">
              <h5 class="fw-bold text-slate-900 mb-0">{{ reasonModal.title }}</h5>
              <button type="button" class="btn-close" @click="reasonModal = null"></button>
            </div>
            <div class="modal-body px-4 py-3">
              <label class="form-label small fw-semibold">{{ reasonModal.label }}</label>
              <textarea v-model="reasonText" rows="3" class="form-control rounded-lg"></textarea>
            </div>
            <div class="modal-footer bg-light px-4 py-3">
              <button class="btn btn-outline-secondary rounded-lg" @click="reasonModal = null">Voltar</button>
              <button class="btn btn-danger rounded-lg fw-semibold" :disabled="reasonModal.required && !reasonText.trim()" @click="confirmReason">
                {{ reasonModal.confirmLabel }}
              </button>
            </div>
          </div>
        </div>
      </div>

      <!-- Modal: receber pagamento -->
      <div v-if="showPayment" class="modal-overlay" @click.self="showPayment = false">
        <div class="modal-dialog modal-dialog-centered" style="max-width: 560px;">
          <div class="modal-content bg-white shadow-lg border-0 rounded-xl overflow-hidden">
            <div class="modal-header px-4 py-3 border-bottom">
              <div>
                <h5 class="fw-bold text-slate-900 mb-0">Receber pagamento</h5>
                <small class="text-muted">OS {{ order?.reference_number }} • em aberto {{ formatCurrency(amountDue) }}</small>
              </div>
              <button type="button" class="btn-close" @click="showPayment = false"></button>
            </div>
            <div class="modal-body px-4 py-3">
              <div v-if="paymentLoading && !cashSession" class="text-center py-3"><div class="spinner-border spinner-border-sm"></div></div>

              <div v-else-if="!cashSession" class="alert alert-warning mb-0">
                <i class="bi bi-lock me-1"></i> Nenhum caixa aberto para o seu usuário.
                <a href="#" @click.prevent="router.push({ name: 'cash' })">Abrir o caixa</a> e volte para lançar o pagamento.
              </div>

              <template v-else>
                <div v-if="paymentError" class="alert alert-danger py-2 small">{{ paymentError }}</div>
                <div v-for="(split, index) in splits" :key="index" class="row g-2 align-items-end mb-2">
                  <div class="col-7">
                    <label v-if="index === 0" class="form-label small fw-semibold">Forma de pagamento</label>
                    <select v-model="split.payment_method_id" class="form-select rounded-lg">
                      <option v-for="m in paymentMethods" :key="m.id" :value="m.id">{{ m.name }}</option>
                    </select>
                  </div>
                  <div class="col-4">
                    <label v-if="index === 0" class="form-label small fw-semibold">Valor</label>
                    <input v-model="split.amount" type="number" min="0.01" step="0.01" class="form-control rounded-lg" />
                  </div>
                  <div class="col-1">
                    <button v-if="splits.length > 1" class="btn btn-outline-danger btn-sm" @click="removeSplit(index)"><i class="bi bi-x"></i></button>
                  </div>
                </div>
                <button class="btn btn-link btn-sm px-0" @click="addSplit"><i class="bi bi-plus"></i> Dividir em outra forma</button>
                <div class="d-flex justify-content-between small border-top pt-2 mt-2">
                  <span class="text-muted">Restante</span>
                  <span :class="splitsRemaining < 0 ? 'text-danger fw-bold' : 'fw-semibold'">{{ formatCurrency(splitsRemaining) }}</span>
                </div>
              </template>
            </div>
            <div v-if="cashSession" class="modal-footer bg-light px-4 py-3">
              <button class="btn btn-outline-secondary rounded-lg" @click="showPayment = false">Cancelar</button>
              <button class="btn btn-success rounded-lg fw-semibold" :disabled="paymentLoading" @click="submitPayment">
                <span v-if="paymentLoading" class="spinner-border spinner-border-sm me-1"></span>
                Lançar no caixa
              </button>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.text-slate-900 { color: #0f172a; }
.text-slate-700 { color: #334155; }
.bg-slate-900 { background-color: #0f172a; }
.rounded-xl { border-radius: 12px; }
.rounded-lg { border-radius: 8px; }
.bg-primary-soft { background-color: rgba(13, 110, 253, 0.1); }
.bg-secondary-soft { background-color: rgba(108, 117, 125, 0.12); }
.bg-success-soft { background-color: rgba(40, 167, 69, 0.1); }
.bg-warning-soft { background-color: rgba(255, 193, 7, 0.15); }
.bg-danger-soft { background-color: rgba(220, 53, 69, 0.1); }
.bg-info-soft { background-color: rgba(13, 202, 240, 0.12); }
.bg-dark-soft { background-color: rgba(33, 37, 41, 0.1); }
.text-warning { color: #b58100 !important; }
.table th {
  font-weight: 600;
  text-transform: uppercase;
  font-size: 0.7rem;
  letter-spacing: 0.5px;
  color: #334155;
  border-bottom: none;
}
.btn-whatsapp { background-color: #25d366; border-color: #25d366; color: #fff; }
.btn-whatsapp:hover { background-color: #1ebe5b; color: #fff; }
.catalog-list { max-height: 340px; overflow-y: auto; }

.timeline-step { color: #94a3b8; flex: 1; position: relative; }
.timeline-step:not(:last-child)::after {
  content: '';
  position: absolute;
  top: 18px;
  left: calc(50% + 22px);
  width: calc(100% - 44px);
  height: 2px;
  background: #e2e8f0;
}
.timeline-step.done:not(:last-child)::after { background: #198754; }
.timeline-circle {
  width: 36px;
  height: 36px;
  border-radius: 50%;
  border: 2px solid #e2e8f0;
  background: #fff;
  display: flex;
  align-items: center;
  justify-content: center;
}
.timeline-step.done { color: #198754; }
.timeline-step.done .timeline-circle { border-color: #198754; background: #198754; color: #fff; }
.timeline-step.current { color: #0f172a; }
.timeline-step.current .timeline-circle { border-color: #0f172a; background: #0f172a; color: #fff; }

.form-control:focus, .form-select:focus {
  border-color: #0f172a;
  box-shadow: 0 0 0 0.2rem rgba(15, 23, 42, 0.15);
}
.modal-overlay {
  position: fixed;
  top: 0;
  left: 0;
  width: 100vw;
  height: 100vh;
  background-color: rgba(15, 23, 42, 0.65);
  backdrop-filter: blur(4px);
  z-index: 1050;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 1.5rem;
}
.modal-dialog { width: 100%; margin: auto; }
.modal-content { background-color: #ffffff !important; }
</style>
