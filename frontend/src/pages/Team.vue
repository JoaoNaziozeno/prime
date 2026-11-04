<script setup>
import { ref, computed, onMounted, onUnmounted, watch } from 'vue';
import Sidebar from '../components/Sidebar.vue';
import { teamService } from '../services/teamService';
import { useAuthStore } from '../stores/auth';

const authStore = useAuthStore();

const employees = ref([]);
const pagination = ref({});
const loading = ref(false);
const error = ref('');
const flashMessage = ref('');

// Filtros
const search = ref('');
const functionFilter = ref('all');
const statusFilter = ref('all');

// Modal de Cadastro / Edição (3 blocos: Dados, Trabalho, Acesso ao sistema)
const showModal = ref(false);
const isEditing = ref(false);
const editingId = ref(null);
const submitLoading = ref(false);
const formError = ref('');

// Modal / Card de Convite Gerado (Link + Botão WhatsApp)
const inviteResult = ref(null);
const copiedInvite = ref(false);

const FUNCTION_OPTIONS = [
  { value: 'mechanic', label: 'Mecânico', icon: 'bi-wrench-adjustable' },
  { value: 'electrician', label: 'Eletricista', icon: 'bi-lightning-charge-fill' },
  { value: 'bodyworker', label: 'Funileiro', icon: 'bi-hammer' },
  { value: 'attendant', label: 'Atendente', icon: 'bi-headset' },
  { value: 'other', label: 'Outro', icon: 'bi-person-workspace' },
];

const PROFILE_OPTIONS = [
  {
    value: 'Mecânico',
    label: 'Mecânico',
    description: 'Vê e atualiza apenas as OS e serviços atribuídos a ele. Sem valores de custo/margem e sem caixa.',
  },
  {
    value: 'Balcão',
    label: 'Balcão',
    description: 'Acessa OS, orçamentos, clientes, veículos e caixa. Vê preço de venda, mas não custo/margem, equipe ou configurações.',
  },
  {
    value: 'Dono',
    label: 'Dono',
    description: 'Acesso total ao sistema, custos, margens, caixa, equipe e configurações da oficina.',
  },
];

const COLOR_SWATCHES = [
  '#3B82F6',
  '#10B981',
  '#F59E0B',
  '#EF4444',
  '#8B5CF6',
  '#EC4899',
  '#0EA5E9',
  '#64748B',
];

const defaultForm = () => ({
  name: '',
  nickname: '',
  whatsapp: '',
  cpf: '',
  hired_at: '',
  color: '#3B82F6',
  function: 'mechanic',
  status: 'active',
  has_system_access: false,
  email: '',
  profile: 'Mecânico',
});

const form = ref(defaultForm());

const flash = (msg) => {
  flashMessage.value = msg;
  setTimeout(() => {
    if (flashMessage.value === msg) flashMessage.value = '';
  }, 4000);
};

const formatPhoneMask = (val) => {
  const digits = String(val || '').replace(/\D/g, '').slice(0, 11);
  if (digits.length <= 2) return digits;
  if (digits.length <= 6) return `(${digits.slice(0, 2)}) ${digits.slice(2)}`;
  if (digits.length <= 10) return `(${digits.slice(0, 2)}) ${digits.slice(2, 6)}-${digits.slice(6)}`;
  return `(${digits.slice(0, 2)}) ${digits.slice(2, 7)}-${digits.slice(7)}`;
};

const formatCpfMask = (val) => {
  const digits = String(val || '').replace(/\D/g, '').slice(0, 11);
  if (digits.length <= 3) return digits;
  if (digits.length <= 6) return `${digits.slice(0, 3)}.${digits.slice(3)}`;
  if (digits.length <= 9) return `${digits.slice(0, 3)}.${digits.slice(3, 6)}.${digits.slice(6)}`;
  return `${digits.slice(0, 3)}.${digits.slice(3, 6)}.${digits.slice(6, 9)}-${digits.slice(9)}`;
};

const onWhatsappInput = (e) => {
  form.value.whatsapp = formatPhoneMask(e.target.value);
};

const onCpfInput = (e) => {
  form.value.cpf = formatCpfMask(e.target.value);
};

// Sugere perfil padrão ao trocar a função quando está criando novo cadastro
watch(
  () => form.value.function,
  (fn) => {
    if (!isEditing.value) {
      if (fn === 'attendant') {
        form.value.profile = 'Balcão';
      } else if (fn === 'mechanic' || fn === 'electrician' || fn === 'bodyworker') {
        form.value.profile = 'Mecânico';
      }
    }
  }
);

const fetchTeam = async () => {
  loading.value = true;
  error.value = '';
  try {
    const params = {};
    if (search.value.trim()) params.search = search.value.trim();
    if (functionFilter.value !== 'all') params.function = functionFilter.value;
    if (statusFilter.value !== 'all') params.status = statusFilter.value;

    const { data } = await teamService.list(params);
    employees.value = data.data || [];
    pagination.value = data.pagination || {};
  } catch (err) {
    error.value = err.response?.data?.message || 'Não foi possível carregar a equipe da oficina.';
  } finally {
    loading.value = false;
  }
};

let searchTimer = null;
watch([search, functionFilter, statusFilter], () => {
  clearTimeout(searchTimer);
  searchTimer = setTimeout(fetchTeam, 250);
});

const openCreateModal = () => {
  form.value = defaultForm();
  isEditing.value = false;
  editingId.value = null;
  formError.value = '';
  showModal.value = true;
};

const openEditModal = (emp) => {
  form.value = {
    name: emp.name || '',
    nickname: emp.nickname || '',
    whatsapp: formatPhoneMask(emp.whatsapp || ''),
    cpf: formatCpfMask(emp.cpf || ''),
    hired_at: emp.hired_at || '',
    color: emp.color || '#3B82F6',
    function: emp.function || 'other',
    status: emp.status || 'active',
    has_system_access: Boolean(emp.has_system_access),
    email: emp.email || '',
    profile: emp.profile || 'Mecânico',
  };
  isEditing.value = true;
  editingId.value = emp.id;
  formError.value = '';
  showModal.value = true;
};

const closeModal = () => {
  showModal.value = false;
  formError.value = '';
};

const buildFrontendInviteUrl = (token) => {
  const tenantSlug = authStore.tenantSlug || 'default';
  return `${window.location.origin}/convite/${encodeURIComponent(tenantSlug)}/${token}`;
};

const buildWhatsappUrl = (emp, inviteUrl) => {
  if (emp.whatsapp_url) return emp.whatsapp_url;
  const displayName = emp.display_name || emp.nickname || emp.name;
  const message = `Olá, ${displayName}! Você foi convidado(a) para acessar o sistema da oficina. Crie sua senha pelo link de uso único: ${inviteUrl}`;
  const digits = String(emp.whatsapp || '').replace(/\D/g, '');
  if (!digits) return `https://wa.me/?text=${encodeURIComponent(message)}`;
  const number = digits.startsWith('55') ? digits : `55${digits}`;
  return `https://wa.me/${number}?text=${encodeURIComponent(message)}`;
};

const handleSubmit = async () => {
  formError.value = '';
  submitLoading.value = true;

  try {
    const payload = {
      name: form.value.name.trim(),
      nickname: form.value.nickname?.trim() || null,
      whatsapp: form.value.whatsapp || null,
      cpf: form.value.cpf ? form.value.cpf.replace(/\D/g, '') : null,
      hired_at: form.value.hired_at || null,
      color: form.value.color || '#3B82F6',
      function: form.value.function,
      status: form.value.status,
      has_system_access: Boolean(form.value.has_system_access),
      email: form.value.has_system_access ? form.value.email?.trim() : null,
      profile: form.value.has_system_access ? form.value.profile : null,
    };

    const response = isEditing.value
      ? await teamService.update(editingId.value, payload)
      : await teamService.create(payload);

    const saved = response.data?.data || response.data;
    closeModal();
    await fetchTeam();

    if (saved?.invite_token) {
      const inviteUrl = buildFrontendInviteUrl(saved.invite_token);
      inviteResult.value = {
        employee: saved,
        inviteUrl,
        whatsappUrl: buildWhatsappUrl(saved, inviteUrl),
      };
    } else {
      flash(isEditing.value ? 'Cadastro atualizado com sucesso.' : 'Membro da equipe cadastrado com sucesso.');
    }
  } catch (err) {
    const errors = err.response?.data?.errors;
    if (errors) {
      formError.value = Object.values(errors).flat().join(' ');
    } else {
      formError.value = err.response?.data?.message || 'Não foi possível salvar o cadastro.';
    }
  } finally {
    submitLoading.value = false;
  }
};

const handleGenerateInvite = async (emp) => {
  try {
    const { data } = await teamService.generateInvite(emp.id);
    const saved = data.data || data;
    const inviteUrl = buildFrontendInviteUrl(saved.invite_token);
    inviteResult.value = {
      employee: saved,
      inviteUrl,
      whatsappUrl: buildWhatsappUrl(saved, inviteUrl),
    };
    await fetchTeam();
  } catch (err) {
    error.value = err.response?.data?.message || 'Não foi possível gerar o link de convite.';
  }
};

const copyInviteLink = async () => {
  if (!inviteResult.value?.inviteUrl) return;
  try {
    await navigator.clipboard.writeText(inviteResult.value.inviteUrl);
    copiedInvite.value = true;
    setTimeout(() => (copiedInvite.value = false), 2000);
  } catch {
    window.prompt('Copie o link de convite:', inviteResult.value.inviteUrl);
  }
};

const handleInactivate = async (emp) => {
  const displayName = emp.display_name || emp.name;
  const confirmMsg = emp.has_system_access
    ? `Deseja inativar "${displayName}"? O acesso ao sistema também será desativado imediatamente e o histórico de OS será preservado.`
    : `Deseja inativar "${displayName}"? O histórico de OS com esta pessoa será preservado.`;

  if (!window.confirm(confirmMsg)) return;

  try {
    await teamService.inactivate(emp.id);
    flash(`${displayName} foi inativado(a).`);
    await fetchTeam();
  } catch (err) {
    error.value = err.response?.data?.message || 'Erro ao inativar membro da equipe.';
  }
};

const handleReactivate = async (emp) => {
  try {
    await teamService.update(emp.id, { status: 'active' });
    flash(`${emp.display_name || emp.name} foi reativado(a).`);
    await fetchTeam();
  } catch (err) {
    error.value = err.response?.data?.message || 'Erro ao reativar membro da equipe.';
  }
};

const activeCount = computed(() => employees.value.filter((e) => e.status === 'active').length);
const withAccessCount = computed(() => employees.value.filter((e) => e.has_system_access).length);

const handleKeyDown = (e) => {
  if (e.key === 'Escape') {
    if (inviteResult.value) inviteResult.value = null;
    else if (showModal.value) closeModal();
  }
};

onMounted(() => {
  window.addEventListener('keydown', handleKeyDown);
  fetchTeam();
});

onUnmounted(() => {
  window.removeEventListener('keydown', handleKeyDown);
});
</script>

<template>
  <div class="d-flex min-vh-100 bg-light-subtle">
    <Sidebar />

    <div class="main-content flex-grow-1 p-4" style="margin-left: 260px;">
      <div class="container-fluid max-w-7xl">
        <!-- Cabeçalho -->
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
          <div>
            <h3 class="fw-bold text-slate-900 mb-1">Equipe da Oficina</h3>
            <p class="text-muted small mb-0">
              Uma pessoa = um cadastro. Configure função na oficina e, quando necessário, libere o acesso ao sistema.
            </p>
          </div>
          <button class="btn btn-primary rounded-lg fw-semibold px-4 py-2 shadow-xs" @click="openCreateModal">
            <i class="bi bi-person-plus-fill me-2"></i>Adicionar à Equipe
          </button>
        </div>

        <!-- Resumo rápido -->
        <div class="row g-3 mb-4">
          <div class="col-md-4">
            <div class="card border-0 shadow-xs rounded-xl p-3">
              <div class="d-flex align-items-center justify-content-between">
                <div>
                  <span class="text-muted small fw-semibold d-block">Pessoas Ativas</span>
                  <span class="fs-4 fw-bold text-slate-900">{{ activeCount }}</span>
                </div>
                <div class="icon-circle bg-primary-soft text-primary">
                  <i class="bi bi-people-fill fs-5"></i>
                </div>
              </div>
            </div>
          </div>
          <div class="col-md-4">
            <div class="card border-0 shadow-xs rounded-xl p-3">
              <div class="d-flex align-items-center justify-content-between">
                <div>
                  <span class="text-muted small fw-semibold d-block">Com Acesso ao Sistema</span>
                  <span class="fs-4 fw-bold text-slate-900">{{ withAccessCount }}</span>
                </div>
                <div class="icon-circle bg-success-soft text-success">
                  <i class="bi bi-shield-check fs-5"></i>
                </div>
              </div>
            </div>
          </div>
          <div class="col-md-4">
            <div class="card border-0 shadow-xs rounded-xl p-3">
              <div class="d-flex align-items-center justify-content-between">
                <div>
                  <span class="text-muted small fw-semibold d-block">Total Cadastrado</span>
                  <span class="fs-4 fw-bold text-slate-900">{{ employees.length }}</span>
                </div>
                <div class="icon-circle bg-secondary-soft text-secondary">
                  <i class="bi bi-person-badge fs-5"></i>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- Feedback / Alertas -->
        <div v-if="flashMessage" class="alert alert-success rounded-lg py-2 px-3 small mb-3 d-flex justify-content-between align-items-center">
          <span><i class="bi bi-check-circle-fill me-2"></i>{{ flashMessage }}</span>
          <button type="button" class="btn-close btn-sm" @click="flashMessage = ''"></button>
        </div>

        <div v-if="error" class="alert alert-danger rounded-lg py-2 px-3 small mb-3 d-flex justify-content-between align-items-center">
          <span><i class="bi bi-exclamation-triangle-fill me-2"></i>{{ error }}</span>
          <button type="button" class="btn-close btn-sm" @click="error = ''"></button>
        </div>

        <!-- Barra de Busca e Filtros -->
        <div class="card border-0 shadow-xs rounded-xl mb-4">
          <div class="card-body p-3">
            <div class="row g-2 align-items-center">
              <div class="col-md-6">
                <div class="input-group">
                  <span class="input-group-text bg-white border-end-0 text-muted">
                    <i class="bi bi-search"></i>
                  </span>
                  <input
                    v-model="search"
                    type="text"
                    class="form-control border-start-0"
                    placeholder="Buscar por nome, apelido, WhatsApp ou CPF..."
                  />
                </div>
              </div>
              <div class="col-md-3">
                <select v-model="functionFilter" class="form-select">
                  <option value="all">Todas as funções</option>
                  <option v-for="fn in FUNCTION_OPTIONS" :key="fn.value" :value="fn.value">
                    {{ fn.label }}
                  </option>
                </select>
              </div>
              <div class="col-md-3">
                <select v-model="statusFilter" class="form-select">
                  <option value="all">Todos os status</option>
                  <option value="active">Somente ativos</option>
                  <option value="inactive">Somente inativos</option>
                </select>
              </div>
            </div>
          </div>
        </div>

        <!-- Tabela da Equipe -->
        <div class="card border-0 shadow-xs rounded-xl overflow-hidden">
          <div v-if="loading" class="p-5 text-center text-muted">
            <div class="spinner-border spinner-border-sm me-2"></div>Carregando equipe...
          </div>

          <div v-else-if="employees.length === 0" class="p-5 text-center">
            <i class="bi bi-people fs-1 text-muted d-block mb-2"></i>
            <h6 class="fw-bold text-slate-900 mb-1">Nenhuma pessoa encontrada</h6>
            <p class="text-muted small mb-3">Cadastre os mecânicos, eletricistas, funileiros e atendentes da oficina.</p>
            <button class="btn btn-sm btn-primary rounded-lg fw-semibold" @click="openCreateModal">
              <i class="bi bi-plus-lg me-1"></i>Adicionar primeira pessoa
            </button>
          </div>

          <div v-else class="table-responsive">
            <table class="table align-middle mb-0">
              <thead class="table-light">
                <tr>
                  <th class="ps-4">Nome / Apelido</th>
                  <th>Função</th>
                  <th class="text-center">OS em andamento</th>
                  <th>Acesso ao Sistema</th>
                  <th>Status</th>
                  <th class="text-end pe-4">Ações</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="emp in employees" :key="emp.id" :class="{ 'opacity-75 bg-light': emp.status === 'inactive' }">
                  <td class="ps-4">
                    <div class="d-flex align-items-center gap-3">
                      <div
                        class="avatar-dot rounded-circle d-flex align-items-center justify-content-center text-white fw-bold"
                        :style="{ backgroundColor: emp.color || '#3B82F6' }"
                      >
                        {{ (emp.display_name || emp.name || '?').charAt(0).toUpperCase() }}
                      </div>
                      <div>
                        <div class="fw-bold text-slate-900">
                          {{ emp.nickname || emp.name }}
                          <span v-if="emp.nickname" class="text-muted fw-normal small ms-1">({{ emp.name }})</span>
                        </div>
                        <div class="small text-muted d-flex flex-wrap gap-2">
                          <span v-if="emp.whatsapp"><i class="bi bi-whatsapp text-success me-1"></i>{{ formatPhoneMask(emp.whatsapp) }}</span>
                          <span v-if="emp.cpf">• CPF: {{ formatCpfMask(emp.cpf) }}</span>
                        </div>
                      </div>
                    </div>
                  </td>

                  <td>
                    <span class="badge bg-primary-soft text-primary px-2.5 py-1 rounded-pill fw-semibold">
                      {{ emp.function_label }}
                    </span>
                  </td>

                  <td class="text-center">
                    <span
                      class="badge rounded-pill px-2.5 py-1 fw-bold"
                      :class="emp.active_orders_count > 0 ? 'bg-warning-soft text-warning-emphasis' : 'bg-light text-muted border'"
                    >
                      {{ emp.active_orders_count || 0 }} OS
                    </span>
                  </td>

                  <td>
                    <template v-if="emp.has_system_access">
                      <div class="d-flex align-items-center gap-2">
                        <span class="badge bg-dark text-white rounded-pill px-2.5 py-1">
                          {{ emp.profile || 'Acesso ativo' }}
                        </span>
                        <span
                          v-if="emp.invite_status === 'pending'"
                          class="badge bg-warning-soft text-warning-emphasis"
                          title="Aguardando a pessoa criar a senha pelo link"
                        >
                          Convite pendente
                        </span>
                        <span
                          v-else-if="emp.invite_status === 'expired'"
                          class="badge bg-danger-soft text-danger"
                        >
                          Convite expirado
                        </span>
                      </div>
                      <small class="text-muted d-block mt-0.5">{{ emp.email }}</small>
                    </template>
                    <span v-else class="text-muted small">Sem acesso ao sistema</span>
                  </td>

                  <td>
                    <span
                      class="badge rounded-pill px-2.5 py-1"
                      :class="emp.status === 'active' ? 'bg-success-soft text-success' : 'bg-secondary-soft text-secondary'"
                    >
                      {{ emp.status === 'active' ? 'Ativo' : 'Inativo' }}
                    </span>
                  </td>

                  <td class="text-end pe-4">
                    <div class="d-inline-flex gap-1">
                      <button
                        v-if="emp.has_system_access && emp.status === 'active'"
                        class="btn btn-sm btn-outline-success rounded-lg"
                        title="Gerar / Enviar convite pelo WhatsApp"
                        @click="handleGenerateInvite(emp)"
                      >
                        <i class="bi bi-whatsapp"></i>
                      </button>

                      <button
                        class="btn btn-sm btn-outline-primary rounded-lg"
                        title="Editar cadastro"
                        @click="openEditModal(emp)"
                      >
                        <i class="bi bi-pencil"></i>
                      </button>

                      <button
                        v-if="emp.status === 'active'"
                        class="btn btn-sm btn-outline-danger rounded-lg"
                        title="Inativar cadastro"
                        @click="handleInactivate(emp)"
                      >
                        Inativar
                      </button>

                      <button
                        v-else
                        class="btn btn-sm btn-outline-secondary rounded-lg"
                        title="Reativar cadastro"
                        @click="handleReactivate(emp)"
                      >
                        Reativar
                      </button>
                    </div>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>

    <!-- Modal em 3 Blocos: Dados, Trabalho e Acesso ao Sistema -->
    <div v-if="showModal" class="modal-overlay" @click.self="closeModal">
      <div class="modal-dialog modal-dialog-centered" style="max-width: 680px; width: 100%;">
        <div class="modal-content bg-white shadow-lg border-0 rounded-xl overflow-hidden">
          <div class="modal-header px-4 py-3 border-bottom bg-light-subtle">
            <div>
              <h5 class="fw-bold text-slate-900 mb-0">
                {{ isEditing ? 'Editar Membro da Equipe' : 'Novo Membro da Equipe' }}
              </h5>
              <small class="text-muted">Preencha os dados pessoais, função na oficina e opção de acesso ao sistema</small>
            </div>
            <button type="button" class="btn-close" @click="closeModal"></button>
          </div>

          <form @submit.prevent="handleSubmit">
            <div class="modal-body px-4 py-4" style="max-height: 75vh; overflow-y: auto;">
              <div v-if="formError" class="alert alert-danger rounded-lg py-2 px-3 small mb-3">
                <i class="bi bi-exclamation-triangle-fill me-2"></i>{{ formError }}
              </div>

              <!-- BLOCO 1: DADOS -->
              <div class="form-block mb-4">
                <h6 class="fw-bold text-slate-900 mb-3 d-flex align-items-center gap-2">
                  <span class="block-number">1</span> Dados Pessoais
                </h6>
                <div class="row g-3">
                  <div class="col-md-7">
                    <label class="form-label small fw-semibold">Nome completo <span class="text-danger">*</span></label>
                    <input
                      v-model="form.name"
                      type="text"
                      required
                      class="form-control rounded-lg"
                      placeholder="Ex: Carlos Eduardo da Silva"
                    />
                  </div>
                  <div class="col-md-5">
                    <label class="form-label small fw-semibold">Apelido na oficina (aparece na OS)</label>
                    <input
                      v-model="form.nickname"
                      type="text"
                      class="form-control rounded-lg"
                      placeholder="Ex: Carlão"
                    />
                  </div>
                  <div class="col-md-4">
                    <label class="form-label small fw-semibold">WhatsApp</label>
                    <input
                      :value="form.whatsapp"
                      @input="onWhatsappInput"
                      type="text"
                      class="form-control rounded-lg"
                      placeholder="(11) 99999-9999"
                    />
                  </div>
                  <div class="col-md-4">
                    <label class="form-label small fw-semibold">CPF (opcional)</label>
                    <input
                      :value="form.cpf"
                      @input="onCpfInput"
                      type="text"
                      class="form-control rounded-lg"
                      placeholder="000.000.000-00"
                    />
                  </div>
                  <div class="col-md-4">
                    <label class="form-label small fw-semibold">Admitido em</label>
                    <input v-model="form.hired_at" type="date" class="form-control rounded-lg" />
                  </div>
                  <div class="col-12">
                    <label class="form-label small fw-semibold d-block">Cor de identificação na agenda</label>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                      <button
                        v-for="swatch in COLOR_SWATCHES"
                        :key="swatch"
                        type="button"
                        class="color-swatch rounded-circle border-0"
                        :class="{ 'swatch-selected': form.color === swatch }"
                        :style="{ backgroundColor: swatch }"
                        @click="form.color = swatch"
                      ></button>
                    </div>
                  </div>
                </div>
              </div>

              <!-- BLOCO 2: TRABALHO -->
              <div class="form-block mb-4 pt-3 border-top">
                <h6 class="fw-bold text-slate-900 mb-3 d-flex align-items-center gap-2">
                  <span class="block-number">2</span> Trabalho na Oficina
                </h6>
                <div class="row g-2">
                  <div v-for="fn in FUNCTION_OPTIONS" :key="fn.value" class="col-6 col-md-4">
                    <button
                      type="button"
                      class="w-100 btn text-start p-2.5 rounded-lg border d-flex align-items-center gap-2"
                      :class="form.function === fn.value ? 'border-primary bg-primary-soft text-primary fw-bold' : 'bg-white text-slate-700'"
                      @click="form.function = fn.value"
                    >
                      <i :class="['bi', fn.icon]"></i>
                      <span class="small">{{ fn.label }}</span>
                    </button>
                  </div>
                </div>
              </div>

              <!-- BLOCO 3: ACESSO AO SISTEMA -->
              <div class="form-block pt-3 border-top">
                <div class="d-flex justify-content-between align-items-center mb-3">
                  <div>
                    <h6 class="fw-bold text-slate-900 mb-0 d-flex align-items-center gap-2">
                      <span class="block-number">3</span> Acesso ao Sistema
                    </h6>
                    <small class="text-muted">Ative apenas se esta pessoa precisar entrar no sistema com login próprio</small>
                  </div>
                  <div class="form-check form-switch fs-5 mb-0">
                    <input
                      id="toggleSystemAccess"
                      v-model="form.has_system_access"
                      class="form-check-input"
                      type="checkbox"
                      role="switch"
                    />
                  </div>
                </div>

                <div v-if="form.has_system_access" class="bg-light rounded-xl p-3 border">
                  <div class="mb-3">
                    <label class="form-label small fw-semibold">E-mail de acesso <span class="text-danger">*</span></label>
                    <input
                      v-model="form.email"
                      type="email"
                      :required="form.has_system_access"
                      class="form-control rounded-lg bg-white"
                      placeholder="nome@oficina.com.br"
                    />
                  </div>

                  <label class="form-label small fw-semibold d-block">Perfil de permissão <span class="text-danger">*</span></label>
                  <div class="d-flex flex-column gap-2">
                    <label
                      v-for="prof in PROFILE_OPTIONS"
                      :key="prof.value"
                      class="p-2.5 rounded-lg border bg-white d-flex align-items-start gap-2 cursor-pointer"
                      :class="{ 'border-primary ring-primary': form.profile === prof.value }"
                    >
                      <input
                        v-model="form.profile"
                        type="radio"
                        name="profile"
                        :value="prof.value"
                        class="form-check-input mt-1"
                      />
                      <div>
                        <div class="fw-bold small text-slate-900">{{ prof.label }}</div>
                        <div class="text-muted" style="font-size: 0.78rem;">{{ prof.description }}</div>
                      </div>
                    </label>
                  </div>

                  <div class="alert alert-info py-2 px-3 small mt-3 mb-0">
                    <i class="bi bi-whatsapp me-1"></i>
                    Você não precisa definir senha. Ao salvar, geraremos um <strong>link de convite de uso único</strong> para enviar pelo WhatsApp e a própria pessoa criará sua senha.
                  </div>
                </div>
              </div>
            </div>

            <div class="modal-footer bg-light px-4 py-3">
              <button type="button" class="btn btn-outline-secondary rounded-lg" @click="closeModal">Cancelar</button>
              <button type="submit" class="btn btn-primary rounded-lg fw-semibold px-4" :disabled="submitLoading">
                <span v-if="submitLoading" class="spinner-border spinner-border-sm me-1"></span>
                {{ isEditing ? 'Salvar alterações' : 'Cadastrar na Equipe' }}
              </button>
            </div>
          </form>
        </div>
      </div>
    </div>

    <!-- Modal: Link de Convite Gerado + Botão WhatsApp -->
    <div v-if="inviteResult" class="modal-overlay" @click.self="inviteResult = null">
      <div class="modal-dialog modal-dialog-centered" style="max-width: 520px; width: 100%;">
        <div class="modal-content bg-white shadow-lg border-0 rounded-xl overflow-hidden">
          <div class="modal-header px-4 py-3 border-bottom bg-success-soft">
            <h5 class="fw-bold text-success mb-0">
              <i class="bi bi-check-circle-fill me-2"></i>Convite pronto para envio
            </h5>
            <button type="button" class="btn-close" @click="inviteResult = null"></button>
          </div>
          <div class="modal-body p-4">
            <p class="small text-slate-700 mb-3">
              Envie o link abaixo para <strong>{{ inviteResult.employee.display_name || inviteResult.employee.name }}</strong> criar a própria senha. O link é de uso único e válido por 7 dias.
            </p>

            <div class="input-group input-group-sm mb-3">
              <input :value="inviteResult.inviteUrl" readonly class="form-control font-monospace" @focus="$event.target.select()" />
              <button class="btn btn-outline-secondary" type="button" @click="copyInviteLink">
                <i class="bi" :class="copiedInvite ? 'bi-check-lg' : 'bi-clipboard'"></i>
                {{ copiedInvite ? 'Copiado!' : 'Copiar' }}
              </button>
            </div>

            <a
              :href="inviteResult.whatsappUrl"
              target="_blank"
              rel="noopener"
              class="btn btn-success w-100 rounded-lg fw-semibold py-2.5"
            >
              <i class="bi bi-whatsapp me-2"></i>Enviar convite pelo WhatsApp
            </a>
          </div>
          <div class="modal-footer bg-light px-4 py-2">
            <button type="button" class="btn btn-sm btn-secondary rounded-lg" @click="inviteResult = null">Fechar</button>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.text-slate-900 { color: #0f172a; }
.text-slate-700 { color: #334155; }
.rounded-xl { border-radius: 12px; }
.rounded-lg { border-radius: 8px; }
.bg-primary-soft { background-color: rgba(13, 110, 253, 0.1); }
.bg-success-soft { background-color: rgba(25, 135, 84, 0.12); }
.bg-warning-soft { background-color: rgba(255, 193, 7, 0.18); }
.bg-danger-soft { background-color: rgba(220, 53, 69, 0.12); }
.bg-secondary-soft { background-color: rgba(108, 117, 125, 0.12); }

.icon-circle {
  width: 44px;
  height: 44px;
  border-radius: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
}

.avatar-dot {
  width: 38px;
  height: 38px;
  font-size: 0.95rem;
  flex-shrink: 0;
}

.block-number {
  width: 24px;
  height: 24px;
  border-radius: 50%;
  background-color: #0f172a;
  color: #fff;
  font-size: 0.75rem;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}

.color-swatch {
  width: 28px;
  height: 28px;
  cursor: pointer;
  transition: transform 0.15s ease;
}

.swatch-selected {
  transform: scale(1.2);
  box-shadow: 0 0 0 2px #fff, 0 0 0 4px #0f172a;
}

.modal-overlay {
  position: fixed;
  inset: 0;
  background-color: rgba(15, 23, 42, 0.55);
  z-index: 1050;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 1rem;
}

.cursor-pointer {
  cursor: pointer;
}
</style>

