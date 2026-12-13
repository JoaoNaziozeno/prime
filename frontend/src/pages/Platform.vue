<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import { useAuthStore } from '../stores/auth';
import platformService, { TENANT_ENVIRONMENTS, TENANT_STATUS } from '../services/platformService';
import Sidebar from '../components/Sidebar.vue';

const authStore = useAuthStore();

const activeTab = ref('tenants');
const error = ref('');
const success = ref('');

const extractError = (err, fallback) => {
  const data = err.response?.data;
  if (data?.errors) return Object.values(data.errors).flat()[0];
  return data?.error || data?.message || fallback;
};

const flash = (message) => {
  success.value = message;
  setTimeout(() => {
    if (success.value === message) success.value = '';
  }, 4000);
};

const formatDate = (value) => (value ? new Date(value).toLocaleDateString('pt-BR') : '—');
const envInfo = (env) => TENANT_ENVIRONMENTS[env] || { label: env, color: 'secondary' };
const statusInfo = (status) => TENANT_STATUS[status] || { label: status, color: 'secondary' };

// ---------------------------------------------------------------------------
// Oficinas
// ---------------------------------------------------------------------------
const tenants = ref([]);
const plans = ref([]);
const loadingTenants = ref(false);
const actionLoading = ref(null); // id da oficina com ação em andamento

const fetchTenants = async () => {
  loadingTenants.value = true;
  try {
    const response = await platformService.listTenants();
    tenants.value = response.data.data || [];
  } catch (err) {
    error.value = extractError(err, 'Erro ao carregar as oficinas.');
  } finally {
    loadingTenants.value = false;
  }
};

const fetchPlans = async () => {
  try {
    const response = await platformService.listPlans();
    plans.value = response.data.data || [];
  } catch (err) {
    console.error('Erro ao carregar planos:', err);
  }
};

const tenantStats = computed(() => ({
  total: tenants.value.length,
  production: tenants.value.filter((t) => t.environment === 'production' && t.status === 'active').length,
  pending: tenants.value.filter((t) => t.status === 'setup').length,
  paused: tenants.value.filter((t) => t.status === 'paused').length,
}));

// Resultado com a senha provisória e o convite do dono (mostrado uma única vez)
const accessResult = ref(null);
const copiedField = ref('');

const inviteUrlFor = (slug, token) => `${window.location.origin}/convite/${encodeURIComponent(slug)}/${token}`;

const showAccessResult = (tenant, ownerPassword, inviteToken) => {
  accessResult.value = {
    tenant,
    password: ownerPassword,
    inviteUrl: inviteToken ? inviteUrlFor(tenant.slug, inviteToken) : null,
  };
};

const whatsappUrl = computed(() => {
  const result = accessResult.value;
  if (!result?.inviteUrl) return '';
  const owner = result.tenant.owner || {};
  const firstName = (owner.name || '').split(' ')[0];
  const message = [
    `Olá${firstName ? `, ${firstName}` : ''}! Seu acesso ao Prime ERP da ${result.tenant.name} está pronto.`,
    `Seu login é o e-mail ${owner.email}. Crie sua senha por este link de uso único: ${result.inviteUrl}`,
  ].join('\n\n');
  const digits = String(owner.whatsapp || '').replace(/\D/g, '');
  const phone = digits.length === 10 || digits.length === 11 ? `55${digits}` : digits;
  return `${phone ? `https://wa.me/${phone}` : 'https://wa.me/'}?text=${encodeURIComponent(message)}`;
});

const copy = async (text, field) => {
  try {
    await navigator.clipboard.writeText(text);
    copiedField.value = field;
    setTimeout(() => (copiedField.value = ''), 2000);
  } catch {
    window.prompt('Copie:', text);
  }
};

// Assistente "Nova oficina"
const showWizard = ref(false);
const wizardStep = ref(1);
const wizardError = ref('');
const wizardSubmitting = ref(false);
const slugEdited = ref(false);

const emptyForm = () => ({
  name: '',
  slug: '',
  cnpj: '',
  phone: '',
  email: '',
  city: '',
  state: '',
  plan_id: plans.value[0]?.id || null,
  environment: 'production',
  owner_name: '',
  owner_email: '',
  owner_whatsapp: '',
});
const form = ref(emptyForm());

const slugify = (value) => String(value || '')
  .normalize('NFD')
  .replace(/[̀-ͯ]/g, '')
  .toLowerCase()
  .replace(/[^a-z0-9]+/g, '-')
  .replace(/^-+|-+$/g, '')
  .slice(0, 40);

watch(() => form.value.name, (name) => {
  if (!slugEdited.value) form.value.slug = slugify(name);
});

const openWizard = () => {
  form.value = emptyForm();
  slugEdited.value = false;
  wizardStep.value = 1;
  wizardError.value = '';
  showWizard.value = true;
};

const validateWizardStep = () => {
  wizardError.value = '';
  const f = form.value;
  if (wizardStep.value === 1) {
    if (!f.name.trim()) wizardError.value = 'Informe o nome da oficina.';
    else if (f.cnpj.replace(/\D/g, '').length !== 14) wizardError.value = 'Informe o CNPJ com 14 dígitos.';
    else if (f.slug.length < 3) wizardError.value = 'O endereço de acesso precisa ter pelo menos 3 caracteres.';
    else if (f.state && f.state.length !== 2) wizardError.value = 'Use a sigla do estado (ex.: MG).';
  } else if (wizardStep.value === 2) {
    if (!f.plan_id) wizardError.value = 'Escolha um plano.';
  } else if (wizardStep.value === 3) {
    if (!f.owner_name.trim() || !f.owner_email.trim()) wizardError.value = 'Informe nome e e-mail do dono.';
  }
  return !wizardError.value;
};

const nextWizardStep = () => {
  if (validateWizardStep()) wizardStep.value++;
};

const submitWizard = async () => {
  if (!validateWizardStep()) return;
  wizardSubmitting.value = true;
  wizardError.value = '';
  try {
    const payload = { ...form.value, state: form.value.state.toUpperCase() || null };
    const response = await platformService.createTenant(payload);
    showWizard.value = false;
    showAccessResult(response.data.tenant, response.data.owner_password, response.data.invite_token);
    await fetchTenants();
  } catch (err) {
    wizardError.value = extractError(err, 'Erro ao cadastrar a oficina.');
    if (err.response?.data?.detail) wizardError.value += ` (${err.response.data.detail})`;
    // Falha numa etapa: a oficina já aparece na lista com "Reprocessar"
    if (err.response?.status === 500) fetchTenants();
  } finally {
    wizardSubmitting.value = false;
  }
};

const retryTenant = async (tenant) => {
  actionLoading.value = tenant.id;
  error.value = '';
  try {
    const response = await platformService.retryTenant(tenant.id);
    if (response.data.owner_password || response.data.invite_token) {
      showAccessResult(response.data.tenant, response.data.owner_password, response.data.invite_token);
    }
    flash(`Cadastro da oficina ${tenant.name} concluído.`);
    await fetchTenants();
  } catch (err) {
    error.value = extractError(err, 'O cadastro parou novamente.') + (err.response?.data?.detail ? ` (${err.response.data.detail})` : '');
    await fetchTenants();
  } finally {
    actionLoading.value = null;
  }
};

const toggleTenantStatus = async (tenant) => {
  const pausing = tenant.status === 'active';
  if (pausing && !window.confirm(`Pausar a oficina ${tenant.name}? Ninguém dela conseguirá usar o sistema até reativar.`)) return;
  actionLoading.value = tenant.id;
  error.value = '';
  try {
    await platformService.updateTenantStatus(tenant.id, pausing ? 'paused' : 'active');
    flash(pausing ? `Oficina ${tenant.name} pausada.` : `Oficina ${tenant.name} reativada.`);
    await fetchTenants();
  } catch (err) {
    error.value = extractError(err, 'Não foi possível alterar o status.');
  } finally {
    actionLoading.value = null;
  }
};

const resetOwnerAccess = async (tenant) => {
  if (!window.confirm(`Gerar nova senha provisória e novo convite para o dono da ${tenant.name}? A senha atual dele deixa de funcionar.`)) return;
  actionLoading.value = tenant.id;
  error.value = '';
  try {
    const response = await platformService.resetOwnerAccess(tenant.id);
    showAccessResult(tenant, response.data.owner_password, response.data.invite_token);
  } catch (err) {
    error.value = extractError(err, 'Não foi possível gerar o novo acesso.');
  } finally {
    actionLoading.value = null;
  }
};

// Exclusão (só demonstração/homologação)
const deleteTarget = ref(null);
const deleteConfirm = ref('');
const deleteLoading = ref(false);

const openDelete = (tenant) => {
  deleteTarget.value = tenant;
  deleteConfirm.value = '';
};

const confirmDelete = async () => {
  deleteLoading.value = true;
  try {
    await platformService.deleteTenant(deleteTarget.value.id, deleteConfirm.value.trim());
    flash(`Oficina ${deleteTarget.value.name} e o banco de dados dela foram excluídos.`);
    deleteTarget.value = null;
    await fetchTenants();
  } catch (err) {
    error.value = extractError(err, 'Não foi possível excluir a oficina.');
    deleteTarget.value = null;
  } finally {
    deleteLoading.value = false;
  }
};

// ---------------------------------------------------------------------------
// Super administradores
// ---------------------------------------------------------------------------
const superAdmins = ref([]);
const loadingAdmins = ref(false);
const showAdminForm = ref(false);
const adminForm = ref({ name: '', email: '' });
const adminFormError = ref('');
const adminSubmitting = ref(false);
const newAdminPassword = ref(null);

const fetchSuperAdmins = async () => {
  loadingAdmins.value = true;
  try {
    const response = await platformService.listSuperAdmins();
    superAdmins.value = response.data.data || [];
  } catch (err) {
    error.value = extractError(err, 'Erro ao carregar os super administradores.');
  } finally {
    loadingAdmins.value = false;
  }
};

const submitAdmin = async () => {
  adminFormError.value = '';
  if (!adminForm.value.name.trim() || !adminForm.value.email.trim()) {
    adminFormError.value = 'Informe nome e e-mail.';
    return;
  }
  adminSubmitting.value = true;
  try {
    const response = await platformService.createSuperAdmin(adminForm.value);
    showAdminForm.value = false;
    newAdminPassword.value = response.data.password
      ? { email: response.data.data.email, password: response.data.password }
      : null;
    flash(response.data.password
      ? 'Super administrador criado.'
      : `${response.data.data.email} já tinha conta e foi promovido a super administrador (a senha continua a dele).`);
    adminForm.value = { name: '', email: '' };
    await fetchSuperAdmins();
  } catch (err) {
    adminFormError.value = extractError(err, 'Não foi possível criar o super administrador.');
  } finally {
    adminSubmitting.value = false;
  }
};

const toggleAdmin = async (admin) => {
  if (admin.is_active && !window.confirm(`Desativar ${admin.name}? As sessões abertas dele serão encerradas.`)) return;
  error.value = '';
  try {
    await platformService.setSuperAdminActive(admin.id, !admin.is_active);
    await fetchSuperAdmins();
  } catch (err) {
    error.value = extractError(err, 'Não foi possível alterar o super administrador.');
  }
};

watch(activeTab, (tab) => {
  if (tab === 'admins' && superAdmins.value.length === 0) fetchSuperAdmins();
});

onMounted(async () => {
  await fetchPlans();
  fetchTenants();
});
</script>

<template>
  <div class="d-flex">
    <Sidebar />

    <div class="flex-grow-1 min-vh-100 p-4" style="margin-left: 260px;">
      <header class="d-flex justify-content-between align-items-center pb-4 mb-4 border-bottom">
        <div>
          <span class="text-muted small fw-bold text-uppercase tracking-wider">Administração</span>
          <h1 class="h3 fw-bold text-slate-900 mb-0 font-headline">Plataforma Prime ERP</h1>
        </div>
        <span class="badge bg-slate-900 text-white px-3 py-2 fw-semibold">
          <i class="bi bi-shield-lock me-1"></i> Super administrador: {{ authStore.user?.name }}
        </span>
      </header>

      <div v-if="error" class="alert alert-danger rounded-lg shadow-sm d-flex justify-content-between align-items-center">
        <span><i class="bi bi-exclamation-triangle me-2"></i>{{ error }}</span>
        <button type="button" class="btn-close" @click="error = ''"></button>
      </div>
      <div v-if="success" class="alert alert-success rounded-lg shadow-sm">
        <i class="bi bi-check-circle me-2"></i>{{ success }}
      </div>

      <ul class="nav nav-pills mb-4 gap-2">
        <li class="nav-item">
          <button class="nav-link fw-semibold" :class="{ active: activeTab === 'tenants' }" @click="activeTab = 'tenants'">
            <i class="bi bi-buildings me-1"></i> Oficinas
          </button>
        </li>
        <li class="nav-item">
          <button class="nav-link fw-semibold" :class="{ active: activeTab === 'admins' }" @click="activeTab = 'admins'">
            <i class="bi bi-person-gear me-1"></i> Super administradores
          </button>
        </li>
      </ul>

      <!-- ================= OFICINAS ================= -->
      <template v-if="activeTab === 'tenants'">
        <div class="row mb-4">
          <div v-for="card in [
            { label: 'Oficinas cadastradas', value: tenantStats.total, color: 'slate-900', icon: 'bi-buildings' },
            { label: 'Em produção', value: tenantStats.production, color: 'success', icon: 'bi-check-circle' },
            { label: 'Cadastro incompleto', value: tenantStats.pending, color: 'warning', icon: 'bi-hourglass-split' },
            { label: 'Pausadas', value: tenantStats.paused, color: 'secondary', icon: 'bi-pause-circle' },
          ]" :key="card.label" class="col-md-3 mb-3">
            <div class="card border-0 shadow-xs rounded-xl h-100">
              <div class="card-body d-flex justify-content-between align-items-center">
                <div>
                  <p class="text-muted small fw-semibold mb-1">{{ card.label }}</p>
                  <h3 class="fw-bold mb-0" :class="`text-${card.color}`">{{ card.value }}</h3>
                </div>
                <i class="bi fs-3 opacity-50" :class="[card.icon, `text-${card.color}`]"></i>
              </div>
            </div>
          </div>
        </div>

        <div class="card border-0 shadow-xs rounded-xl overflow-hidden">
          <div class="card-header bg-white border-0 pt-3 px-4 d-flex justify-content-between align-items-center">
            <h6 class="fw-bold text-slate-900 mb-0">Oficinas (tenants)</h6>
            <button class="btn btn-primary fw-semibold rounded-lg d-flex align-items-center gap-2" @click="openWizard">
              <i class="bi bi-plus-lg"></i> Nova oficina
            </button>
          </div>
          <div class="card-body p-0">
            <div v-if="loadingTenants" class="text-center py-5"><div class="spinner-border text-primary"></div></div>
            <p v-else-if="tenants.length === 0" class="text-muted text-center py-5 mb-0">Nenhuma oficina cadastrada.</p>
            <div v-else class="table-responsive">
              <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                  <tr>
                    <th class="ps-4">Oficina</th>
                    <th>Tipo</th>
                    <th>Status</th>
                    <th>Plano</th>
                    <th>Dono</th>
                    <th>Desde</th>
                    <th class="text-end pe-4">Ações</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="tenant in tenants" :key="tenant.id">
                    <td class="ps-4">
                      <div class="fw-semibold text-slate-900">{{ tenant.name || '—' }}</div>
                      <small class="text-muted font-monospace">{{ tenant.slug }} · {{ tenant.database_name }}</small>
                      <div v-if="tenant.status === 'setup' && tenant.provisioning?.error" class="small text-danger mt-1">
                        <i class="bi bi-exclamation-circle"></i>
                        Parou em "{{ tenant.provisioning.failed_step }}": {{ tenant.provisioning.error }}
                      </div>
                    </td>
                    <td>
                      <span class="badge rounded-pill" :class="`bg-${envInfo(tenant.environment).color}-soft text-${envInfo(tenant.environment).color}`">
                        {{ envInfo(tenant.environment).label }}
                      </span>
                    </td>
                    <td>
                      <span class="badge rounded-pill" :class="`bg-${statusInfo(tenant.status).color}-soft text-${statusInfo(tenant.status).color}`">
                        {{ statusInfo(tenant.status).label }}
                      </span>
                    </td>
                    <td class="small">{{ tenant.plan?.name || '—' }}</td>
                    <td class="small">
                      <div>{{ tenant.owner?.name || '—' }}</div>
                      <span class="text-muted">{{ tenant.owner?.email }}</span>
                    </td>
                    <td class="small text-muted">{{ formatDate(tenant.created_at) }}</td>
                    <td class="text-end pe-4 text-nowrap">
                      <span v-if="actionLoading === tenant.id" class="spinner-border spinner-border-sm text-primary"></span>
                      <template v-else>
                        <button v-if="tenant.status === 'setup'" class="btn btn-sm btn-warning rounded-lg me-1" @click="retryTenant(tenant)">
                          <i class="bi bi-arrow-repeat"></i> Reprocessar
                        </button>
                        <template v-else>
                          <button v-if="tenant.owner" class="btn btn-sm btn-outline-primary rounded-lg me-1" title="Nova senha provisória e convite do dono" @click="resetOwnerAccess(tenant)">
                            <i class="bi bi-key"></i>
                          </button>
                          <button class="btn btn-sm btn-outline-secondary rounded-lg me-1" :title="tenant.status === 'active' ? 'Pausar' : 'Reativar'" @click="toggleTenantStatus(tenant)">
                            <i class="bi" :class="tenant.status === 'active' ? 'bi-pause' : 'bi-play'"></i>
                          </button>
                        </template>
                        <button v-if="tenant.environment !== 'production'" class="btn btn-sm btn-outline-danger rounded-lg" title="Excluir oficina e banco" @click="openDelete(tenant)">
                          <i class="bi bi-trash"></i>
                        </button>
                      </template>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </template>

      <!-- ================= SUPER ADMINISTRADORES ================= -->
      <template v-if="activeTab === 'admins'">
        <div v-if="newAdminPassword" class="alert alert-warning rounded-xl d-flex justify-content-between align-items-center">
          <div>
            <strong>Senha provisória de {{ newAdminPassword.email }}:</strong>
            <code class="fs-6 ms-2">{{ newAdminPassword.password }}</code>
            <div class="small">Ela só aparece agora. Repasse por um canal seguro e peça para trocar no primeiro acesso.</div>
          </div>
          <div class="d-flex gap-2">
            <button class="btn btn-sm btn-outline-dark" @click="copy(newAdminPassword.password, 'admin')">
              <i class="bi" :class="copiedField === 'admin' ? 'bi-check-lg' : 'bi-clipboard'"></i>
            </button>
            <button class="btn-close" @click="newAdminPassword = null"></button>
          </div>
        </div>

        <div class="card border-0 shadow-xs rounded-xl overflow-hidden">
          <div class="card-header bg-white border-0 pt-3 px-4 d-flex justify-content-between align-items-center">
            <div>
              <h6 class="fw-bold text-slate-900 mb-0">Super administradores</h6>
              <small class="text-muted">Acesso total à plataforma: cadastram oficinas e outros super administradores.</small>
            </div>
            <button class="btn btn-primary fw-semibold rounded-lg" @click="showAdminForm = !showAdminForm; adminFormError = ''">
              <i class="bi bi-plus-lg"></i> Novo super administrador
            </button>
          </div>

          <div v-if="showAdminForm" class="px-4 pb-3">
            <div v-if="adminFormError" class="alert alert-danger py-2 small">{{ adminFormError }}</div>
            <div class="row g-2 align-items-end">
              <div class="col-md-4">
                <label class="form-label small fw-semibold">Nome</label>
                <input v-model="adminForm.name" type="text" class="form-control rounded-lg" />
              </div>
              <div class="col-md-5">
                <label class="form-label small fw-semibold">E-mail</label>
                <input v-model="adminForm.email" type="email" class="form-control rounded-lg" />
              </div>
              <div class="col-md-3">
                <button class="btn btn-success w-100 rounded-lg fw-semibold" :disabled="adminSubmitting" @click="submitAdmin">
                  <span v-if="adminSubmitting" class="spinner-border spinner-border-sm me-1"></span>
                  Salvar
                </button>
              </div>
            </div>
            <small class="text-muted">Se o e-mail já tiver conta (ex.: dono de uma oficina), a conta é promovida e mantém a senha atual.</small>
          </div>

          <div class="card-body p-0">
            <div v-if="loadingAdmins" class="text-center py-5"><div class="spinner-border text-primary"></div></div>
            <table v-else class="table align-middle mb-0">
              <thead class="table-light">
                <tr>
                  <th class="ps-4">Nome</th>
                  <th>E-mail</th>
                  <th>2FA</th>
                  <th>Último acesso</th>
                  <th>Status</th>
                  <th class="text-end pe-4"></th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="admin in superAdmins" :key="admin.id">
                  <td class="ps-4 fw-semibold">
                    {{ admin.name }}
                    <span v-if="admin.is_me" class="badge bg-light text-dark border ms-1">você</span>
                  </td>
                  <td class="small">{{ admin.email }}</td>
                  <td>
                    <span v-if="admin.two_factor_enabled" class="badge bg-success-soft text-success">Ativo</span>
                    <span v-else class="badge bg-warning-soft text-warning" title="Recomendado ativar a autenticação em dois fatores">Desligado</span>
                  </td>
                  <td class="small text-muted">{{ admin.last_login_at ? new Date(admin.last_login_at).toLocaleString('pt-BR') : 'Nunca' }}</td>
                  <td>
                    <span class="badge rounded-pill" :class="admin.is_active ? 'bg-success-soft text-success' : 'bg-secondary-soft text-secondary'">
                      {{ admin.is_active ? 'Ativo' : 'Desativado' }}
                    </span>
                  </td>
                  <td class="text-end pe-4">
                    <button v-if="!admin.is_me" class="btn btn-sm rounded-lg" :class="admin.is_active ? 'btn-outline-danger' : 'btn-outline-success'" @click="toggleAdmin(admin)">
                      {{ admin.is_active ? 'Desativar' : 'Reativar' }}
                    </button>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </template>

      <!-- Modal: assistente Nova oficina -->
      <div v-if="showWizard" class="modal-overlay" @click.self="!wizardSubmitting && (showWizard = false)">
        <div class="modal-dialog modal-dialog-centered" style="max-width: 720px;">
          <div class="modal-content bg-white shadow-lg border-0 rounded-xl overflow-hidden">
            <div class="modal-header px-4 py-3 border-bottom">
              <div>
                <h5 class="fw-bold text-slate-900 mb-0">Nova oficina</h5>
                <small class="text-muted">Cria a empresa, o banco de dados, as migrações e o acesso do dono</small>
              </div>
              <div class="d-flex align-items-center gap-3">
                <span class="badge bg-light text-slate-700 border px-3 py-1.5 rounded-pill small">Passo {{ wizardStep }} de 3</span>
                <button type="button" class="btn-close" :disabled="wizardSubmitting" @click="showWizard = false"></button>
              </div>
            </div>

            <div class="modal-body px-4 py-4">
              <div v-if="wizardError" class="alert alert-danger py-2 small">{{ wizardError }}</div>

              <div v-if="wizardSubmitting" class="text-center py-4">
                <div class="spinner-border text-primary mb-3"></div>
                <p class="fw-semibold mb-1">Configurando a oficina {{ form.name }}...</p>
                <small class="text-muted">Criando o banco de dados, rodando as migrações e preparando os dados iniciais. Pode levar alguns segundos.</small>
              </div>

              <template v-else>
                <!-- Passo 1: dados da oficina -->
                <div v-if="wizardStep === 1" class="row g-3">
                  <div class="col-md-8">
                    <label class="form-label small fw-semibold">Nome da oficina *</label>
                    <input v-model="form.name" type="text" class="form-control rounded-lg" placeholder="Auto Center São Jorge" />
                  </div>
                  <div class="col-md-4">
                    <label class="form-label small fw-semibold">CNPJ *</label>
                    <input v-model="form.cnpj" type="text" class="form-control rounded-lg" placeholder="00.000.000/0000-00" />
                  </div>
                  <div class="col-12">
                    <label class="form-label small fw-semibold">Endereço de acesso *</label>
                    <div class="input-group">
                      <span class="input-group-text font-monospace small">prime_tenant_</span>
                      <input
                        :value="form.slug"
                        type="text"
                        class="form-control font-monospace"
                        @input="slugEdited = true; form.slug = slugify($event.target.value)"
                      />
                    </div>
                    <small class="text-muted">Identifica a oficina no login e no nome do banco. Não dá para mudar depois.</small>
                  </div>
                  <div class="col-md-4">
                    <label class="form-label small fw-semibold">Telefone</label>
                    <input v-model="form.phone" type="tel" class="form-control rounded-lg" />
                  </div>
                  <div class="col-md-4">
                    <label class="form-label small fw-semibold">E-mail da oficina</label>
                    <input v-model="form.email" type="email" class="form-control rounded-lg" />
                  </div>
                  <div class="col-md-3">
                    <label class="form-label small fw-semibold">Cidade</label>
                    <input v-model="form.city" type="text" class="form-control rounded-lg" />
                  </div>
                  <div class="col-md-1">
                    <label class="form-label small fw-semibold">UF</label>
                    <input v-model="form.state" type="text" maxlength="2" class="form-control rounded-lg text-uppercase" />
                  </div>
                </div>

                <!-- Passo 2: plano e tipo -->
                <div v-if="wizardStep === 2">
                  <label class="form-label small fw-semibold">Plano *</label>
                  <div class="row g-2 mb-4">
                    <div v-for="plan in plans" :key="plan.id" class="col-md-4">
                      <button
                        type="button"
                        class="card w-100 text-start p-3 rounded-xl plan-card"
                        :class="{ selected: form.plan_id === plan.id }"
                        @click="form.plan_id = plan.id"
                      >
                        <div class="fw-bold">{{ plan.name }}</div>
                        <div class="text-muted small">
                          {{ Number(plan.price).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' }) }} / {{ plan.billing_cycle_days }} dias
                        </div>
                        <div class="small mt-1">{{ plan.max_users }} usuários · {{ plan.max_branches }} filiais</div>
                      </button>
                    </div>
                    <p v-if="plans.length === 0" class="text-danger small">Nenhum plano ativo cadastrado no master.</p>
                  </div>

                  <label class="form-label small fw-semibold">Tipo da oficina</label>
                  <div class="d-flex gap-2 flex-wrap">
                    <button
                      v-for="(env, key) in TENANT_ENVIRONMENTS"
                      :key="key"
                      type="button"
                      class="btn btn-sm rounded-pill"
                      :class="form.environment === key ? `btn-${env.color}` : `btn-outline-${env.color}`"
                      @click="form.environment = key"
                    >
                      {{ env.label }}
                    </button>
                  </div>
                  <small class="text-muted d-block mt-2">Oficinas de produção não podem ser excluídas pelo painel, apenas pausadas.</small>
                </div>

                <!-- Passo 3: dono -->
                <div v-if="wizardStep === 3" class="row g-3">
                  <div class="col-12">
                    <div class="alert alert-info small mb-0">
                      O dono recebe <strong>uma senha provisória</strong> (mostrada só no final) e <strong>um link de convite</strong> pelo WhatsApp para criar a própria senha. Ele entra com o perfil <strong>Dono</strong>.
                    </div>
                  </div>
                  <div class="col-md-6">
                    <label class="form-label small fw-semibold">Nome do dono *</label>
                    <input v-model="form.owner_name" type="text" class="form-control rounded-lg" />
                  </div>
                  <div class="col-md-6">
                    <label class="form-label small fw-semibold">WhatsApp</label>
                    <input v-model="form.owner_whatsapp" type="tel" class="form-control rounded-lg" placeholder="(31) 98888-7777" />
                  </div>
                  <div class="col-12">
                    <label class="form-label small fw-semibold">E-mail (login) *</label>
                    <input v-model="form.owner_email" type="email" class="form-control rounded-lg" />
                  </div>
                </div>
              </template>
            </div>

            <div v-if="!wizardSubmitting" class="modal-footer bg-light px-4 py-3 d-flex justify-content-between">
              <button v-if="wizardStep > 1" class="btn btn-outline-secondary rounded-lg" @click="wizardStep--; wizardError = ''">
                <i class="bi bi-arrow-left"></i> Voltar
              </button>
              <span v-else></span>
              <button v-if="wizardStep < 3" class="btn btn-primary rounded-lg fw-semibold" @click="nextWizardStep">
                Avançar <i class="bi bi-arrow-right"></i>
              </button>
              <button v-else class="btn btn-success rounded-lg fw-semibold" @click="submitWizard">
                <i class="bi bi-rocket-takeoff me-1"></i> Criar oficina
              </button>
            </div>
          </div>
        </div>
      </div>

      <!-- Modal: senha provisória + convite do dono -->
      <div v-if="accessResult" class="modal-overlay">
        <div class="modal-dialog modal-dialog-centered" style="max-width: 560px;">
          <div class="modal-content bg-white shadow-lg border-0 rounded-xl overflow-hidden">
            <div class="modal-header px-4 py-3 border-bottom">
              <h5 class="fw-bold text-slate-900 mb-0">
                <i class="bi bi-check-circle-fill text-success me-1"></i> Acesso do dono — {{ accessResult.tenant.name }}
              </h5>
            </div>
            <div class="modal-body px-4 py-3">
              <div class="alert alert-warning small">
                <i class="bi bi-eye-slash me-1"></i> Estas informações aparecem <strong>só agora</strong>. Copie antes de fechar.
              </div>

              <label class="form-label small fw-semibold">Login</label>
              <input :value="accessResult.tenant.owner?.email" readonly class="form-control mb-3" />

              <template v-if="accessResult.password">
                <label class="form-label small fw-semibold">Senha provisória</label>
                <div class="input-group mb-3">
                  <input :value="accessResult.password" readonly class="form-control font-monospace fw-bold" />
                  <button class="btn btn-outline-secondary" @click="copy(accessResult.password, 'password')">
                    <i class="bi" :class="copiedField === 'password' ? 'bi-check-lg' : 'bi-clipboard'"></i>
                  </button>
                </div>
              </template>

              <template v-if="accessResult.inviteUrl">
                <label class="form-label small fw-semibold">Link de convite (cria a senha própria, válido por 7 dias)</label>
                <div class="input-group mb-3">
                  <input :value="accessResult.inviteUrl" readonly class="form-control font-monospace small" />
                  <button class="btn btn-outline-secondary" @click="copy(accessResult.inviteUrl, 'invite')">
                    <i class="bi" :class="copiedField === 'invite' ? 'bi-check-lg' : 'bi-clipboard'"></i>
                  </button>
                </div>
                <a :href="whatsappUrl" target="_blank" rel="noopener" class="btn btn-whatsapp w-100 fw-semibold rounded-lg">
                  <i class="bi bi-whatsapp me-1"></i> Enviar convite pelo WhatsApp
                </a>
                <small class="text-muted d-block mt-2">A mensagem leva o login e o link de convite. A senha provisória não vai na mensagem.</small>
              </template>
            </div>
            <div class="modal-footer bg-light px-4 py-3">
              <button class="btn btn-primary rounded-lg fw-semibold" @click="accessResult = null">Já copiei, fechar</button>
            </div>
          </div>
        </div>
      </div>

      <!-- Modal: excluir oficina -->
      <div v-if="deleteTarget" class="modal-overlay" @click.self="deleteTarget = null">
        <div class="modal-dialog modal-dialog-centered" style="max-width: 480px;">
          <div class="modal-content bg-white shadow-lg border-0 rounded-xl overflow-hidden">
            <div class="modal-header px-4 py-3 border-bottom">
              <h5 class="fw-bold text-danger mb-0">Excluir oficina</h5>
              <button class="btn-close" @click="deleteTarget = null"></button>
            </div>
            <div class="modal-body px-4 py-3">
              <p class="small">
                Isto apaga a oficina <strong>{{ deleteTarget.name }}</strong> e o banco
                <code>{{ deleteTarget.database_name }}</code> com todos os dados. Não dá para desfazer.
              </p>
              <label class="form-label small fw-semibold">Digite <code>{{ deleteTarget.slug }}</code> para confirmar</label>
              <input v-model="deleteConfirm" type="text" class="form-control font-monospace" />
            </div>
            <div class="modal-footer bg-light px-4 py-3">
              <button class="btn btn-outline-secondary rounded-lg" @click="deleteTarget = null">Cancelar</button>
              <button class="btn btn-danger rounded-lg fw-semibold" :disabled="deleteConfirm.trim() !== deleteTarget.slug || deleteLoading" @click="confirmDelete">
                <span v-if="deleteLoading" class="spinner-border spinner-border-sm me-1"></span>
                Excluir definitivamente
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
.bg-success-soft { background-color: rgba(40, 167, 69, 0.1); }
.bg-warning-soft { background-color: rgba(255, 193, 7, 0.15); }
.bg-info-soft { background-color: rgba(13, 202, 240, 0.12); }
.bg-secondary-soft { background-color: rgba(108, 117, 125, 0.12); }
.bg-danger-soft { background-color: rgba(220, 53, 69, 0.1); }
.text-warning { color: #b58100 !important; }
.nav-pills .nav-link { color: #334155; background: #fff; border: 1px solid #e2e8f0; }
.nav-pills .nav-link.active { background: #0f172a; color: #fff; border-color: #0f172a; }
.table th {
  font-weight: 600;
  text-transform: uppercase;
  font-size: 0.7rem;
  letter-spacing: 0.5px;
  color: #334155;
}
.plan-card { border: 2px solid #e2e8f0; background: #fff; }
.plan-card.selected { border-color: #0d6efd; background: rgba(13, 110, 253, 0.05); }
.btn-whatsapp { background-color: #25d366; border-color: #25d366; color: #fff; }
.btn-whatsapp:hover { background-color: #1ebe5b; color: #fff; }
.modal-overlay {
  position: fixed;
  inset: 0;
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
