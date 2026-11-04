import axios from 'axios';

// Instância própria para a página pública de aprovação: sem token e sem o
// interceptor de 401 do api.js (que redirecionaria o cliente para o /login).
const publicApi = axios.create({
  baseURL: import.meta.env.VITE_API_BASE_URL || 'http://localhost:8000/api',
  headers: {
    'Content-Type': 'application/json',
    Accept: 'application/json',
  },
});

const withTenant = (tenant) => ({ headers: { 'X-Tenant': tenant } });

export const publicQuoteService = {
  get(tenant, token) {
    return publicApi.get(`/public/quotes/${token}`, withTenant(tenant));
  },

  approve(tenant, token) {
    return publicApi.post(`/public/quotes/${token}/approve`, {}, withTenant(tenant));
  },

  reject(tenant, token, reason = null) {
    return publicApi.post(`/public/quotes/${token}/reject`, { reason }, withTenant(tenant));
  },
};

export default publicQuoteService;
