import api from './api';

export const orderService = {
  // Ordens de Serviço
  list(params = {}) {
    return api.get('/orders', { params });
  },

  stats() {
    return api.get('/orders/stats/summary');
  },

  get(orderId) {
    return api.get(`/orders/${orderId}`);
  },

  create(data) {
    return api.post('/orders', data);
  },

  update(orderId, data) {
    return api.put(`/orders/${orderId}`, data);
  },

  // Transições de status
  sendQuote(orderId) {
    return api.post(`/orders/${orderId}/send-quote`);
  },

  approve(orderId, approvedAmount) {
    return api.post(`/orders/${orderId}/approve`, { approved_amount: approvedAmount });
  },

  start(orderId) {
    return api.post(`/orders/${orderId}/start`);
  },

  hold(orderId, reason) {
    return api.post(`/orders/${orderId}/hold`, { reason });
  },

  resume(orderId) {
    return api.post(`/orders/${orderId}/resume`);
  },

  complete(orderId, actualCost) {
    return api.post(`/orders/${orderId}/complete`, { actual_cost: actualCost });
  },

  cancel(orderId, reason = null) {
    return api.post(`/orders/${orderId}/cancel`, { reason });
  },

  // Linhas de serviço (mão de obra)
  addServiceLine(orderId, data) {
    return api.post(`/orders/${orderId}/services`, data);
  },

  updateServiceLine(orderId, lineId, data) {
    return api.put(`/orders/${orderId}/services/${lineId}`, data);
  },

  removeServiceLine(orderId, lineId) {
    return api.delete(`/orders/${orderId}/services/${lineId}`);
  },

  startServiceLine(orderId, lineId) {
    return api.post(`/orders/${orderId}/services/${lineId}/start`);
  },

  completeServiceLine(orderId, lineId) {
    return api.post(`/orders/${orderId}/services/${lineId}/complete`);
  },

  // Linhas de peças (com estoque)
  addProductLine(orderId, data) {
    return api.post(`/orders/${orderId}/products`, data);
  },

  updateProductLine(orderId, lineId, data) {
    return api.put(`/orders/${orderId}/products/${lineId}`, data);
  },

  removeProductLine(orderId, lineId) {
    return api.delete(`/orders/${orderId}/products/${lineId}`);
  },

  // Catálogos usados no orçamento
  searchServices(search) {
    return api.get('/services', { params: { search, per_page: 20 } });
  },

  searchProducts(search) {
    return api.get('/products', { params: { search, per_page: 20 } });
  },

  listAssignableEmployees() {
    return api.get('/employees-options');
  },
};

// Status da OS → rótulo e cor (badge Bootstrap)
export const ORDER_STATUS = {
  draft: { label: 'Rascunho', color: 'secondary', icon: 'bi-pencil' },
  pending_approval: { label: 'Aguardando aprovação', color: 'warning', icon: 'bi-hourglass-split' },
  approved: { label: 'Aprovada', color: 'info', icon: 'bi-hand-thumbs-up' },
  in_progress: { label: 'Em execução', color: 'primary', icon: 'bi-tools' },
  on_hold: { label: 'Pausada', color: 'dark', icon: 'bi-pause-circle' },
  completed: { label: 'Concluída', color: 'success', icon: 'bi-check-circle' },
  cancelled: { label: 'Cancelada', color: 'danger', icon: 'bi-x-circle' },
};

export const formatCurrency = (value) =>
  Number(value || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });

// Placa sem hífen/espaços e em maiúsculas (ABC-1D23 → ABC1D23)
export const normalizePlate = (plate) => String(plate || '').toUpperCase().replace(/[^A-Z0-9]/g, '');

export default orderService;
