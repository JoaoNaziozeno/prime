<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue';
import { useRouter } from 'vue-router';
import { useAuthStore } from '../stores/auth';
import api from '../services/api';
import orderService, { ORDER_STATUS, formatCurrency, normalizePlate } from '../services/orderService';
import Sidebar from '../components/Sidebar.vue';

const router = useRouter();
const authStore = useAuthStore();

// Estados da lista
const orders = ref([]);
const pagination = ref({});
const stats = ref({});
const search = ref('');
const filterStatus = ref('');
const loading = ref(false);
const error = ref('');

const statusFilters = [
  { value: '', label: 'Todas', statKey: 'total' },
  { value: 'draft', label: ORDER_STATUS.draft.label, statKey: 'draft' },
  { value: 'pending_approval', label: ORDER_STATUS.pending_approval.label, statKey: 'pending_approval' },
  { value: 'approved', label: ORDER_STATUS.approved.label, statKey: 'approved' },
  { value: 'in_progress', label: ORDER_STATUS.in_progress.label, statKey: 'in_progress' },
  { value: 'on_hold', label: ORDER_STATUS.on_hold.label, statKey: 'on_hold' },
  { value: 'completed', label: ORDER_STATUS.completed.label, statKey: 'completed' },
  { value: 'cancelled', label: ORDER_STATUS.cancelled.label, statKey: 'cancelled' },
];

const statusInfo = (status) => ORDER_STATUS[status] || { label: status, color: 'secondary', icon: 'bi-circle' };

const formatDate = (value) => (value ? new Date(value).toLocaleDateString('pt-BR') : '—');

// Carregar OS da API
const fetchOrders = async (page = 1) => {
  loading.value = true;
  error.value = '';
  try {
    const params = { page };
    if (search.value.trim()) params.search = search.value.trim();
    if (filterStatus.value) params.status = filterStatus.value;

    const response = await orderService.list(params);
    orders.value = response.data.data || [];
    pagination.value = {
      current_page: response.data.current_page,
      last_page: response.data.last_page,
      total: response.data.total,
    };
  } catch (err) {
    error.value = err.response?.data?.error || err.response?.data?.message || 'Erro ao carregar ordens de serviço.';
  } finally {
    loading.value = false;
  }
};

const fetchStats = async () => {
  try {
    const response = await orderService.stats();
    stats.value = response.data || {};
  } catch (err) {
    console.error('Erro ao carregar estatísticas de OS:', err);
  }
};

// Busca com debounce para não disparar uma requisição por tecla
let searchTimer = null;
watch(search, () => {
  clearTimeout(searchTimer);
  searchTimer = setTimeout(() => fetchOrders(1), 350);
});
watch(filterStatus, () => fetchOrders(1));

const openOrder = (order) => router.push({ name: 'order-detail', params: { id: order.id } });

// ---------------------------------------------------------------------------
// Modal "Nova OS"
// ---------------------------------------------------------------------------
const showModal = ref(false);
const currentStep = ref(1);
const submitLoading = ref(false);
const formError = ref('');

const plateInput = ref('');
const plateSearched = ref(false);
const plateLoading = ref(false);
const foundVehicle = ref(null);

// Cliente: existente (selecionado na busca) ou novo (cadastro rápido)
const customerMode = ref('existing');
const customerSearch = ref('');
const customerResults = ref([]);
const customerLoading = ref(false);
const selectedCustomer = ref(null);
const newCustomer = ref({ name: '', phone: '', type: 'individual' });

const newVehicle = ref({ brand: '', model: '', year: new Date().getFullYear(), type: 'car' });

const orderForm = ref({ description: '', priority: 'medium' });

const resetModal = () => {
  currentStep.value = 1;
  formError.value = '';
  plateInput.value = '';
  plateSearched.value = false;
  foundVehicle.value = null;
  customerMode.value = 'existing';
  customerSearch.value = '';
  customerResults.value = [];
  selectedCustomer.value = null;
  newCustomer.value = { name: '', phone: '', type: 'individual' };
  newVehicle.value = { brand: '', model: '', year: new Date().getFullYear(), type: 'car' };
  orderForm.value = { description: '', priority: 'medium' };
};

const openCreateModal = () => {
  resetModal();
  showModal.value = true;
};

const closeModal = () => {
  showModal.value = false;
};

const handleKeyDown = (e) => {
  if (e.key === 'Escape' && showModal.value) closeModal();
};

const normalizedPlate = computed(() => normalizePlate(plateInput.value));

// Placas podem estar gravadas com ou sem hífen: busca as duas formas e compara normalizado
const searchPlate = async () => {
  formError.value = '';
  if (normalizedPlate.value.length < 7) {
    formError.value = 'Informe a placa completa (7 caracteres).';
    return;
  }

  plateLoading.value = true;
  try {
    const plate = normalizedPlate.value;
    const variants = [plate, `${plate.slice(0, 3)}-${plate.slice(3)}`];
    const responses = await Promise.all(variants.map((term) => api.get('/vehicles', { params: { search: term } })));
    const vehicles = responses.flatMap((r) => r.data.data || []);

    foundVehicle.value = vehicles.find((v) => normalizePlate(v.plate) === plate) || null;
    selectedCustomer.value = foundVehicle.value?.customer || null;
    customerMode.value = 'existing';
    plateSearched.value = true;
  } catch (err) {
    formError.value = err.response?.data?.message || 'Erro ao buscar a placa.';
  } finally {
    plateLoading.value = false;
  }
};

let customerTimer = null;
watch(customerSearch, (term) => {
  clearTimeout(customerTimer);
  if (!term || term.trim().length < 2) {
    customerResults.value = [];
    return;
  }
  customerTimer = setTimeout(async () => {
    customerLoading.value = true;
    try {
      const response = await api.get('/customers', { params: { search: term.trim() } });
      customerResults.value = response.data.data || [];
    } catch (err) {
      console.error('Erro ao buscar clientes:', err);
    } finally {
      customerLoading.value = false;
    }
  }, 300);
});

const selectCustomer = (customer) => {
  selectedCustomer.value = customer;
  customerSearch.value = '';
  customerResults.value = [];
};

// Validação de cada passo antes de avançar
const validateStep = () => {
  formError.value = '';

  if (currentStep.value === 1) {
    if (!plateSearched.value) {
      formError.value = 'Busque a placa antes de continuar.';
      return false;
    }
    if (foundVehicle.value && foundVehicle.value.customer) {
      currentStep.value = 3; // veículo e cliente já cadastrados
      return false;
    }
    return true;
  }

  if (currentStep.value === 2) {
    if (!foundVehicle.value) {
      const v = newVehicle.value;
      if (!v.brand.trim() || !v.model.trim() || !v.year) {
        formError.value = 'Preencha marca, modelo e ano do veículo.';
        return false;
      }
    }
    if (customerMode.value === 'existing' && !selectedCustomer.value) {
      formError.value = 'Selecione um cliente ou cadastre um novo.';
      return false;
    }
    if (customerMode.value === 'new' && !newCustomer.value.name.trim()) {
      formError.value = 'Informe o nome do cliente.';
      return false;
    }
    return true;
  }

  return true;
};

const nextStep = () => {
  if (validateStep()) currentStep.value++;
};

const prevStep = () => {
  formError.value = '';
  if (currentStep.value === 3 && foundVehicle.value?.customer) {
    currentStep.value = 1;
    return;
  }
  currentStep.value--;
};

const extractError = (err, fallback) => {
  const data = err.response?.data;
  if (data?.errors) return Object.values(data.errors).flat()[0];
  return data?.error || data?.message || fallback;
};

// Cria cliente e veículo (se necessário) e depois a OS
const submitOrder = async () => {
  formError.value = '';
  if (!orderForm.value.description.trim()) {
    formError.value = 'Descreva o problema relatado pelo cliente.';
    return;
  }

  submitLoading.value = true;
  try {
    let customer = selectedCustomer.value;
    if (customerMode.value === 'new' && !customer) {
      const res = await api.post('/customers', {
        name: newCustomer.value.name.trim(),
        phone: newCustomer.value.phone.trim() || null,
        type: newCustomer.value.type,
      });
      customer = res.data;
      selectedCustomer.value = customer;
    }

    let vehicle = foundVehicle.value;
    if (!vehicle) {
      const res = await api.post('/vehicles', {
        customer_id: customer.id,
        plate: normalizedPlate.value,
        brand: newVehicle.value.brand.trim(),
        model: newVehicle.value.model.trim(),
        year: Number(newVehicle.value.year),
        type: newVehicle.value.type,
        status: 'maintenance',
      });
      vehicle = res.data;
      foundVehicle.value = vehicle;
    }

    const res = await orderService.create({
      customer_id: customer.id,
      vehicle_id: vehicle.id,
      description: orderForm.value.description.trim(),
      priority: orderForm.value.priority,
    });

    showModal.value = false;
    router.push({ name: 'order-detail', params: { id: res.data.id } });
  } catch (err) {
    formError.value = extractError(err, 'Erro ao abrir a ordem de serviço.');
  } finally {
    submitLoading.value = false;
  }
};

onMounted(() => {
  window.addEventListener('keydown', handleKeyDown);
  fetchOrders(1);
  fetchStats();
});

onUnmounted(() => {
  window.removeEventListener('keydown', handleKeyDown);
  clearTimeout(searchTimer);
  clearTimeout(customerTimer);
});
</script>

<template>
  <div class="d-flex">
    <Sidebar />

    <div class="flex-grow-1 min-vh-100 p-4" style="margin-left: 260px;">
      <!-- Cabeçalho Superior -->
      <header class="d-flex justify-content-between align-items-center pb-4 mb-4 border-bottom">
        <div>
          <span class="text-muted small fw-bold text-uppercase tracking-wider">Operação</span>
          <h1 class="h3 fw-bold text-slate-900 mb-0 font-headline">Ordens de Serviço</h1>
        </div>
        <div class="d-flex align-items-center gap-2">
          <span class="badge bg-slate-900 text-white px-3 py-2 fw-semibold">
            Oficina: {{ authStore.tenantName || 'Carregando...' }}
          </span>
        </div>
      </header>

      <div v-if="error" class="alert alert-danger rounded-lg shadow-sm" role="alert">
        {{ error }}
      </div>

      <!-- Barra de filtros e busca -->
      <div class="card border-0 shadow-xs mb-4 rounded-xl">
        <div class="card-body">
          <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
            <div class="input-group flex-grow-1" style="min-width: 260px; max-width: 420px;">
              <span class="input-group-text bg-white border-end-0 text-muted">
                <i class="bi bi-search"></i>
              </span>
              <input
                v-model="search"
                type="text"
                class="form-control border-start-0 ps-0 rounded-end-lg"
                placeholder="Placa, nº da OS ou cliente..."
              />
            </div>

            <button
              @click="openCreateModal"
              class="btn btn-primary fw-semibold rounded-lg d-flex align-items-center gap-2 shadow-xs"
            >
              <i class="bi bi-plus-lg"></i>
              Nova OS
            </button>
          </div>

          <!-- Chips de status com contagem -->
          <div class="d-flex flex-wrap gap-2">
            <button
              v-for="f in statusFilters"
              :key="f.value"
              type="button"
              @click="filterStatus = f.value"
              class="btn btn-sm rounded-pill fw-semibold d-flex align-items-center gap-2"
              :class="filterStatus === f.value ? 'btn-slate-900' : 'btn-outline-secondary'"
            >
              {{ f.label }}
              <span class="badge rounded-pill" :class="filterStatus === f.value ? 'bg-white text-slate-900' : 'bg-light text-slate-700'">
                {{ stats[f.statKey] ?? 0 }}
              </span>
            </button>
          </div>
        </div>
      </div>

      <!-- Lista -->
      <div class="card border-0 shadow-xs rounded-xl overflow-hidden">
        <div class="card-body p-0">
          <div v-if="loading" class="text-center py-5">
            <div class="spinner-border text-primary" role="status"></div>
            <p class="text-muted mt-2 small">Carregando ordens de serviço...</p>
          </div>

          <div v-else-if="orders.length === 0" class="text-center py-5">
            <div class="mb-3 text-muted">
              <i class="bi bi-clipboard2-x fs-1 opacity-50"></i>
            </div>
            <h6 class="fw-bold text-slate-700">Nenhuma ordem de serviço encontrada</h6>
            <p class="text-muted small mb-3">Ajuste os filtros ou abra uma nova OS a partir da placa do veículo.</p>
            <button @click="openCreateModal" class="btn btn-primary btn-sm rounded-lg fw-semibold">
              <i class="bi bi-plus-lg me-1"></i> Abrir OS
            </button>
          </div>

          <div v-else class="table-responsive">
            <table class="table table-hover align-middle mb-0">
              <thead class="table-light">
                <tr>
                  <th class="ps-4 text-slate-700 fw-bold border-bottom-0">OS</th>
                  <th class="text-slate-700 fw-bold border-bottom-0">Veículo</th>
                  <th class="text-slate-700 fw-bold border-bottom-0">Cliente</th>
                  <th class="text-slate-700 fw-bold border-bottom-0">Relato</th>
                  <th class="text-slate-700 fw-bold border-bottom-0">Total</th>
                  <th class="text-slate-700 fw-bold border-bottom-0">Status</th>
                  <th class="text-end px-4 text-slate-700 fw-bold border-bottom-0">Aberta em</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="order in orders"
                  :key="order.id"
                  @click="openOrder(order)"
                  class="table-row-compact cursor-pointer order-table-row"
                  title="Abrir ordem de serviço"
                >
                  <td class="ps-4">
                    <span class="fw-bold text-slate-900 font-monospace">{{ order.reference_number }}</span>
                  </td>
                  <td>
                    <span v-if="order.vehicle" class="badge bg-light text-slate-900 border font-monospace px-2 py-1">
                      {{ order.vehicle.plate }}
                    </span>
                    <small v-if="order.vehicle" class="text-muted ms-2">{{ order.vehicle.brand }} {{ order.vehicle.model }}</small>
                    <span v-else class="text-muted">—</span>
                  </td>
                  <td>
                    <div class="fw-semibold text-slate-900">{{ order.customer?.name || '—' }}</div>
                    <small v-if="order.customer?.phone" class="text-muted">{{ order.customer.phone }}</small>
                  </td>
                  <td class="text-muted small text-truncate" style="max-width: 260px;">
                    {{ order.description || '—' }}
                  </td>
                  <td class="fw-semibold text-slate-900">{{ formatCurrency(order.estimated_cost) }}</td>
                  <td>
                    <span class="badge rounded-pill px-3 py-2" :class="`bg-${statusInfo(order.status).color}-soft text-${statusInfo(order.status).color}`">
                      <i class="bi me-1" :class="statusInfo(order.status).icon"></i>
                      {{ statusInfo(order.status).label }}
                    </span>
                  </td>
                  <td class="text-end px-4 text-muted small">{{ formatDate(order.created_at) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Paginação -->
        <div v-if="pagination.last_page > 1" class="card-footer bg-white border-0 d-flex justify-content-between align-items-center py-3 px-4 border-top">
          <span class="text-muted small">Total de {{ pagination.total }} ordens de serviço</span>
          <div class="d-flex gap-1">
            <button
              @click="fetchOrders(pagination.current_page - 1)"
              class="btn btn-outline-secondary btn-sm rounded-lg"
              :disabled="pagination.current_page === 1"
            >
              Anterior
            </button>
            <button
              @click="fetchOrders(pagination.current_page + 1)"
              class="btn btn-outline-secondary btn-sm rounded-lg"
              :disabled="pagination.current_page === pagination.last_page"
            >
              Próximo
            </button>
          </div>
        </div>
      </div>

      <!-- Modal Nova OS -->
      <div v-if="showModal" class="modal-overlay" @click.self="closeModal">
        <div class="modal-dialog modal-dialog-centered">
          <div class="modal-content bg-white shadow-lg border-0 rounded-xl overflow-hidden">
            <div class="modal-header bg-white px-4 py-3 border-bottom d-flex justify-content-between align-items-center">
              <div class="d-flex align-items-center gap-3">
                <div class="modal-icon-badge bg-primary-soft text-primary rounded-circle d-flex align-items-center justify-content-center">
                  <i class="bi bi-clipboard2-plus"></i>
                </div>
                <div>
                  <h5 class="fw-bold text-slate-900 mb-0 font-headline">Nova Ordem de Serviço</h5>
                  <small class="text-muted">Comece pela placa: se o veículo não existir, cadastre na hora</small>
                </div>
              </div>
              <div class="d-flex align-items-center gap-3">
                <span class="badge bg-light text-slate-700 border px-3 py-1.5 rounded-pill fw-semibold small">
                  Passo {{ currentStep }} de 3
                </span>
                <button type="button" class="btn-close" @click="closeModal" aria-label="Fechar"></button>
              </div>
            </div>

            <div class="modal-body bg-white px-4 py-4" style="max-height: calc(85vh - 160px); overflow-y: auto;">
              <div v-if="formError" class="alert alert-danger py-2 small rounded-lg">{{ formError }}</div>

              <!-- Passo 1: Placa -->
              <div v-if="currentStep === 1">
                <label class="form-label fw-semibold small text-slate-700">Placa do veículo</label>
                <div class="input-group input-group-lg mb-3">
                  <input
                    v-model="plateInput"
                    @input="plateSearched = false"
                    @keyup.enter="searchPlate"
                    type="text"
                    maxlength="8"
                    class="form-control font-monospace text-uppercase fw-bold"
                    placeholder="ABC1D23"
                    autofocus
                  />
                  <button class="btn btn-slate-900 px-4" type="button" @click="searchPlate" :disabled="plateLoading">
                    <span v-if="plateLoading" class="spinner-border spinner-border-sm"></span>
                    <span v-else><i class="bi bi-search me-1"></i> Buscar</span>
                  </button>
                </div>

                <div v-if="plateSearched && foundVehicle" class="card bg-light border rounded-xl p-3">
                  <div class="d-flex align-items-center gap-3">
                    <div class="icon-circle bg-success-soft text-success"><i class="bi bi-check-circle fs-5"></i></div>
                    <div>
                      <div class="fw-bold text-slate-900">
                        {{ foundVehicle.brand }} {{ foundVehicle.model }} • {{ foundVehicle.year }}
                        <span class="badge bg-white text-slate-900 border font-monospace ms-1">{{ foundVehicle.plate }}</span>
                      </div>
                      <small v-if="foundVehicle.customer" class="text-muted">
                        Cliente: <strong>{{ foundVehicle.customer.name }}</strong>
                        <span v-if="foundVehicle.customer.phone"> • {{ foundVehicle.customer.phone }}</span>
                      </small>
                      <small v-else class="text-warning fw-semibold">Veículo sem cliente vinculado: selecione no próximo passo.</small>
                    </div>
                  </div>
                </div>

                <div v-if="plateSearched && !foundVehicle" class="card bg-warning-soft border-0 rounded-xl p-3">
                  <div class="d-flex align-items-center gap-3">
                    <div class="icon-circle bg-white text-warning"><i class="bi bi-exclamation-circle fs-5"></i></div>
                    <div>
                      <div class="fw-bold text-slate-900">Placa {{ normalizedPlate }} não cadastrada</div>
                      <small class="text-muted">Avance para cadastrar o veículo e o cliente agora mesmo.</small>
                    </div>
                  </div>
                </div>
              </div>

              <!-- Passo 2: Cadastro rápido de veículo e cliente -->
              <div v-if="currentStep === 2">
                <div v-if="!foundVehicle" class="mb-4">
                  <h6 class="fw-bold text-slate-900 mb-3">
                    <i class="bi bi-car-front me-1"></i> Veículo
                    <span class="badge bg-light text-slate-900 border font-monospace ms-1">{{ normalizedPlate }}</span>
                  </h6>
                  <div class="row g-2">
                    <div class="col-md-4">
                      <label class="form-label small fw-semibold text-slate-700">Marca *</label>
                      <input v-model="newVehicle.brand" type="text" class="form-control rounded-lg" placeholder="Volkswagen" />
                    </div>
                    <div class="col-md-4">
                      <label class="form-label small fw-semibold text-slate-700">Modelo *</label>
                      <input v-model="newVehicle.model" type="text" class="form-control rounded-lg" placeholder="Gol 1.6" />
                    </div>
                    <div class="col-md-2">
                      <label class="form-label small fw-semibold text-slate-700">Ano *</label>
                      <input v-model="newVehicle.year" type="number" min="1900" class="form-control rounded-lg" />
                    </div>
                    <div class="col-md-2">
                      <label class="form-label small fw-semibold text-slate-700">Tipo</label>
                      <select v-model="newVehicle.type" class="form-select rounded-lg">
                        <option value="car">Carro</option>
                        <option value="motorcycle">Moto</option>
                        <option value="van">Van</option>
                        <option value="truck">Caminhão</option>
                        <option value="trailer">Carreta</option>
                      </select>
                    </div>
                  </div>
                </div>

                <h6 class="fw-bold text-slate-900 mb-3"><i class="bi bi-person me-1"></i> Cliente</h6>
                <div class="btn-group w-100 mb-3" role="group">
                  <button type="button" class="btn btn-sm" :class="customerMode === 'existing' ? 'btn-slate-900' : 'btn-outline-secondary'" @click="customerMode = 'existing'">
                    Cliente já cadastrado
                  </button>
                  <button type="button" class="btn btn-sm" :class="customerMode === 'new' ? 'btn-slate-900' : 'btn-outline-secondary'" @click="customerMode = 'new'; selectedCustomer = null">
                    Novo cliente
                  </button>
                </div>

                <div v-if="customerMode === 'existing'">
                  <div v-if="selectedCustomer" class="card bg-light border rounded-xl p-3 d-flex flex-row justify-content-between align-items-center">
                    <div>
                      <div class="fw-bold text-slate-900">{{ selectedCustomer.name }}</div>
                      <small class="text-muted">{{ selectedCustomer.phone || selectedCustomer.email || 'Sem contato' }}</small>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-secondary rounded-lg" @click="selectedCustomer = null">Trocar</button>
                  </div>
                  <div v-else class="position-relative">
                    <input v-model="customerSearch" type="text" class="form-control rounded-lg" placeholder="Nome, telefone ou CPF/CNPJ..." />
                    <div v-if="customerLoading" class="small text-muted mt-2">Buscando...</div>
                    <div v-if="customerResults.length" class="list-group mt-2 shadow-xs">
                      <button
                        v-for="c in customerResults"
                        :key="c.id"
                        type="button"
                        class="list-group-item list-group-item-action"
                        @click="selectCustomer(c)"
                      >
                        <div class="fw-semibold">{{ c.name }}</div>
                        <small class="text-muted">{{ c.phone || '' }} {{ c.cpf_cnpj ? `• ${c.cpf_cnpj}` : '' }}</small>
                      </button>
                    </div>
                    <div v-else-if="customerSearch.trim().length >= 2 && !customerLoading" class="small text-muted mt-2">
                      Nenhum cliente encontrado.
                      <a href="#" @click.prevent="customerMode = 'new'; newCustomer.name = customerSearch">Cadastrar "{{ customerSearch }}"</a>
                    </div>
                  </div>
                </div>

                <div v-else class="row g-2">
                  <div class="col-md-6">
                    <label class="form-label small fw-semibold text-slate-700">Nome *</label>
                    <input v-model="newCustomer.name" type="text" class="form-control rounded-lg" />
                  </div>
                  <div class="col-md-4">
                    <label class="form-label small fw-semibold text-slate-700">Telefone / WhatsApp</label>
                    <input v-model="newCustomer.phone" type="tel" class="form-control rounded-lg" placeholder="(11) 98888-7777" />
                  </div>
                  <div class="col-md-2">
                    <label class="form-label small fw-semibold text-slate-700">Tipo</label>
                    <select v-model="newCustomer.type" class="form-select rounded-lg">
                      <option value="individual">PF</option>
                      <option value="company">PJ</option>
                    </select>
                  </div>
                </div>
              </div>

              <!-- Passo 3: Relato do problema -->
              <div v-if="currentStep === 3">
                <div class="card bg-light border rounded-xl p-3 mb-3 small">
                  <div>
                    <i class="bi bi-car-front me-1"></i>
                    <strong class="font-monospace">{{ foundVehicle?.plate || normalizedPlate }}</strong>
                    <span v-if="foundVehicle"> — {{ foundVehicle.brand }} {{ foundVehicle.model }}</span>
                    <span v-else> — {{ newVehicle.brand }} {{ newVehicle.model }}</span>
                  </div>
                  <div class="mt-1">
                    <i class="bi bi-person me-1"></i>
                    {{ selectedCustomer?.name || newCustomer.name }}
                  </div>
                </div>

                <label class="form-label fw-semibold small text-slate-700">Relato do problema *</label>
                <textarea
                  v-model="orderForm.description"
                  rows="4"
                  class="form-control rounded-lg mb-3"
                  placeholder="Ex.: Barulho na suspensão dianteira ao passar em lombadas; luz da injeção acesa."
                ></textarea>

                <label class="form-label fw-semibold small text-slate-700">Prioridade</label>
                <select v-model="orderForm.priority" class="form-select rounded-lg">
                  <option value="low">Baixa</option>
                  <option value="medium">Média</option>
                  <option value="high">Alta</option>
                  <option value="critical">Crítica</option>
                </select>
              </div>
            </div>

            <div class="modal-footer bg-light px-4 py-3 border-top d-flex justify-content-between align-items-center">
              <button
                v-if="currentStep > 1"
                type="button"
                @click="prevStep"
                class="btn btn-outline-secondary fw-semibold rounded-lg px-3"
              >
                <i class="bi bi-arrow-left"></i> Voltar
              </button>
              <span v-else></span>

              <div class="d-flex gap-2">
                <button type="button" @click="closeModal" class="btn btn-outline-secondary fw-semibold rounded-lg px-3">Cancelar</button>
                <button
                  v-if="currentStep < 3"
                  type="button"
                  @click="nextStep"
                  class="btn btn-primary fw-semibold rounded-lg px-4"
                >
                  Avançar <i class="bi bi-arrow-right"></i>
                </button>
                <button
                  v-else
                  type="button"
                  @click="submitOrder"
                  :disabled="submitLoading"
                  class="btn btn-primary fw-semibold rounded-lg px-4 d-flex align-items-center gap-2"
                >
                  <span v-if="submitLoading" class="spinner-border spinner-border-sm"></span>
                  <i v-else class="bi bi-check-lg"></i>
                  Abrir OS
                </button>
              </div>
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
.btn-slate-900 { background-color: #0f172a; border-color: #0f172a; color: #fff; }
.btn-slate-900:hover { background-color: #1e293b; color: #fff; }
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
.icon-circle {
  width: 42px;
  height: 42px;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.modal-icon-badge { width: 40px; height: 40px; }
.table th {
  font-weight: 600;
  text-transform: uppercase;
  font-size: 0.7rem;
  letter-spacing: 0.5px;
  border-bottom: none;
}
.table-row-compact { height: 56px; }
.order-table-row:hover { background-color: #f8fafc; }
.cursor-pointer { cursor: pointer; }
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
  animation: modalFadeIn 0.2s ease-out;
}
.modal-dialog {
  width: 100%;
  max-width: 760px;
  margin: auto;
  animation: modalSlideDown 0.25s cubic-bezier(0.16, 1, 0.3, 1);
}
.modal-content { background-color: #ffffff !important; }
@keyframes modalFadeIn {
  from { opacity: 0; }
  to { opacity: 1; }
}
@keyframes modalSlideDown {
  from { opacity: 0; transform: translateY(-20px) scale(0.98); }
  to { opacity: 1; transform: translateY(0) scale(1); }
}
</style>
