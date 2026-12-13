import api from './api';

// Módulo Plataforma (super administradores). As rotas ficam no master e não usam X-Tenant.
export const platformService = {
  listTenants() {
    return api.get('/platform/tenants');
  },

  listPlans() {
    return api.get('/platform/plans');
  },

  createTenant(data) {
    return api.post('/platform/tenants', data);
  },

  retryTenant(tenantId) {
    return api.post(`/platform/tenants/${tenantId}/retry`);
  },

  updateTenantStatus(tenantId, status) {
    return api.patch(`/platform/tenants/${tenantId}/status`, { status });
  },

  resetOwnerAccess(tenantId) {
    return api.post(`/platform/tenants/${tenantId}/owner-access`);
  },

  deleteTenant(tenantId, confirmSlug) {
    return api.delete(`/platform/tenants/${tenantId}`, { data: { confirm_slug: confirmSlug } });
  },

  listSuperAdmins() {
    return api.get('/platform/super-admins');
  },

  createSuperAdmin(data) {
    return api.post('/platform/super-admins', data);
  },

  setSuperAdminActive(userId, isActive) {
    return api.patch(`/platform/super-admins/${userId}`, { is_active: isActive });
  },
};

export const TENANT_ENVIRONMENTS = {
  production: { label: 'Produção', color: 'success' },
  demo: { label: 'Demonstração', color: 'info' },
  staging: { label: 'Homologação', color: 'warning' },
};

export const TENANT_STATUS = {
  active: { label: 'Ativa', color: 'success' },
  setup: { label: 'Cadastro incompleto', color: 'warning' },
  paused: { label: 'Pausada', color: 'secondary' },
  deleted: { label: 'Excluída', color: 'danger' },
};

export default platformService;
